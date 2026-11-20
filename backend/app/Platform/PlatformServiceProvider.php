<?php

namespace App\Platform;

use App\Platform\Models\Tenant;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class PlatformServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Tenancy::class);
        $this->app->singleton(Entitlements::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([Console\TenantsCreate::class, Console\TenantsList::class, Console\TenantsRun::class,
                Console\TenantsMigrate::class, Console\PlatformDeploy::class, Console\PlansSeed::class, Console\TenantsUsage::class, Console\BillingRun::class]);
        }
        if (! Tenancy::enabled()) {
            return;
        }

        // Queued jobs remember which agency queued them; the worker switches to it before running the job.
        Queue::createPayloadUsing(fn () => ($id = app(Tenancy::class)->id()) ? ['tenant_id' => $id] : []);
        // (A "sync" job runs inside the request that queued it — already in the right agency.)
        Event::listen(JobProcessing::class, function (JobProcessing $e) {
            if ($e->connectionName === 'sync') {
                return;
            }
            $id = $e->job->payload()['tenant_id'] ?? null;
            $id ? app(Tenancy::class)->initialize(Tenant::findOrFail($id)) : app(Tenancy::class)->end();
        });
        Event::listen([JobProcessed::class, JobExceptionOccurred::class], fn ($e) => $e->connectionName === 'sync' ?: app(Tenancy::class)->end());
    }
}
