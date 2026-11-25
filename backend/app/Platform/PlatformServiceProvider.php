<?php

namespace App\Platform;

use App\Platform\Models\Tenant;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class PlatformServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Tenancy::class);
        $this->app->singleton(Entitlements::class);

        // Platform console: our own staff sign in with their own guard (central domain only).
        config(['auth.guards.platform' => ['driver' => 'session', 'provider' => 'platform_users'],
            'auth.providers.platform_users' => ['driver' => 'eloquent', 'model' => Models\PlatformUser::class]]);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([Console\TenantsCreate::class, Console\TenantsList::class, Console\TenantsRun::class,
                Console\TenantsMigrate::class, Console\PlatformDeploy::class, Console\PlansSeed::class, Console\TenantsUsage::class,
                Console\BillingRun::class, Console\PlatformUserCreate::class, Console\TenantsDirectory::class,
                Console\TenantsBackup::class, Console\PlatformDoctor::class, Console\SiteTidy::class]);
        }

        // Settings saved in the console also apply to scheduled work (never while the config cache is being written).
        Event::listen(\Illuminate\Console\Events\CommandStarting::class, function ($e) {
            if (in_array($e->command, ['billing:run', 'queue:work', 'tenants:create', 'tenants:run', 'schedule:run'], true)) {
                PlatformSettings::apply();
            }
        });

        // Rate limits for the public website and console — each with its own counter per visitor.
        $limit = fn (string $name, int $n, int $minutes) => \Illuminate\Support\Facades\RateLimiter::for($name,
            fn ($r) => \Illuminate\Cache\RateLimiting\Limit::perMinutes($minutes, $n)->by($name.'|'.$r->ip()));
        $limit('platform-read', 120, 1);
        $limit('platform-signup', 6, 10);
        $limit('platform-email', 10, 10);
        $limit('platform-login', 10, 5);
        $limit('platform-itn', 300, 1);

        // Everything below only acts inside an agency (an agency is only ever selected with the platform on).

        // Workspace directory: which agencies an email belongs to (hashed), for "find my workspace".
        $dir = fn () => DB::connection('central')->table('workspace_users');
        \App\Models\User::saved(function ($u) use ($dir) {
            if (! ($id = app(Tenancy::class)->id())) {
                return;
            }
            if ($u->wasChanged('email') && $u->getOriginal('email')) {
                $dir()->where('tenant_id', $id)->where('email_hash', hash('sha256', strtolower($u->getOriginal('email'))))->delete();
            }
            $dir()->insertOrIgnore(['email_hash' => hash('sha256', strtolower($u->email)), 'tenant_id' => $id]);
        });
        \App\Models\User::deleted(function ($u) use ($dir) {
            if ($id = app(Tenancy::class)->id()) {
                $dir()->where('tenant_id', $id)->where('email_hash', hash('sha256', strtolower($u->email)))->delete();
            }
        });

        // Queued jobs remember which agency queued them; the worker switches to it before running the job.
        Queue::createPayloadUsing(fn () => ($id = app(Tenancy::class)->id()) ? ['tenant_id' => $id] : []);
        // (A "sync" job runs inside the request that queued it — already in the right agency.)
        Event::listen(JobProcessing::class, function (JobProcessing $e) {
            if ($e->connectionName === 'sync' || ! Tenancy::enabled()) {
                return;
            }
            $id = $e->job->payload()['tenant_id'] ?? null;
            $id ? app(Tenancy::class)->initialize(Tenant::findOrFail($id)) : app(Tenancy::class)->end();
        });
        Event::listen([JobProcessed::class, JobExceptionOccurred::class], fn ($e) => $e->connectionName === 'sync' || ! Tenancy::enabled() ?: app(Tenancy::class)->end());
    }
}
