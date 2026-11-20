<?php

namespace App\Platform;

use App\Models\Setting;
use App\Models\User;
use App\Platform\Models\Tenant;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Password;
use InvalidArgumentException;
use Throwable;

/**
 * Creates a working agency workspace: tenant record → its own database → tables → reference data (roles, pipeline,
 * chart of accounts, records folders) → company details → first admin (emailed a set-password link).
 * Every step is safe to repeat, so a failed set-up can simply be run again (resume()).
 */
class Provisioner
{
    public function __construct(private Tenancy $tenancy) {}

    /**
     * @param  array{slug:string,name:string,email?:string,admin_name?:string,ppra_number?:string,province?:string}  $input
     */
    public function provision(array $input, ?callable $progress = null): Tenant
    {
        $slug = strtolower(trim($input['slug']));
        if ($problem = Tenant::slugProblem($slug)) {
            throw new InvalidArgumentException($problem);
        }
        $tenant = Tenant::create([
            'slug' => $slug, 'name' => trim($input['name']), 'status' => 'provisioning', 'database' => Tenant::databaseFor($slug),
            'email' => $input['email'] ?? null, 'ppra_number' => $input['ppra_number'] ?? null, 'province' => $input['province'] ?? null,
            'data' => ['admin_name' => $input['admin_name'] ?? null],
            'plan_id' => \App\Platform\Models\Plan::where('key', $input['plan'] ?? 'starter')->value('id'),
            'billing_cycle' => ($input['billing_cycle'] ?? 'monthly') === 'annual' ? 'annual' : 'monthly',
        ]);
        $tenant->log('created', 'Workspace requested');

        return $this->resume($tenant, $progress);
    }

    public function resume(Tenant $tenant, ?callable $progress = null): Tenant
    {
        $step = function (string $key, string $label, callable $run) use ($tenant, $progress) {
            $progress && $progress($key, $label);
            $run();
            $tenant->log('step.'.$key, $label);
        };

        @set_time_limit(600);
        try {
            // Never finished before (e.g. interrupted mid-way): start its database again from empty —
            // a half-run migration can't be resumed, and nobody has used the workspace yet.
            if (! $tenant->provisioned_at && Tenancy::creator()->exists($tenant->database) && $tenant->events()->where('type', 'step.database')->exists()) {
                Tenancy::creator()->drop($tenant->database);
                $tenant->events()->where('type', 'like', 'step.%')->delete();
                $tenant->log('restart', 'Set-up started again from an empty database');
            }
            $step('database', 'Creating your database', fn () => Tenancy::creator()->create($tenant->database));
            $this->tenancy->run($tenant, function (Tenant $tenant) use ($step) {
                $step('tables', 'Setting up your books', fn () => $this->call('migrate', ['--force' => true]));
                $step('reference', 'Adding roles, pipeline and chart of accounts', fn () => $this->call('db:seed', ['--class' => ReferenceDataSeeder::class, '--force' => true]));
                $step('brand', 'Adding your agency details', fn () => Setting::current()->update(['company_name' => $tenant->name, 'system_name' => config('platform.product_name')]));
                $step('admin', 'Creating your sign-in', fn () => $this->admin($tenant));
            });
            $tenant->update(['status' => 'trialing', 'provisioned_at' => now(),
                'trial_ends_at' => $tenant->trial_ends_at ?? now()->addDays(config('platform.trial_days'))]);
            $tenant->log('ready', 'Workspace ready at '.$tenant->host());
            $this->welcome($tenant);
            $progress && $progress('ready', 'Ready');
        } catch (Throwable $e) {
            $tenant->update(['status' => 'failed']);
            $tenant->log('failed', mb_substr($e->getMessage(), 0, 250));
            throw $e;
        }

        return $tenant;
    }

    private function welcome(Tenant $tenant): void
    {
        if (! $tenant->email) {
            return;
        }
        try {
            \Illuminate\Support\Facades\Mail::to($tenant->email)->send(new \App\Platform\Mail\PlatformMessage(
                'Your workspace is ready — '.$tenant->host(), 'Welcome to '.config('platform.product_name'), [
                    $tenant->name.' is set up at '.$tenant->host().'.',
                    'Sign in, then follow "Get started": add your logo and colours, invite your team and bring in your listings and clients.',
                    'Your free trial runs until '.$tenant->trial_ends_at?->format('j F Y').'. Install the mobile app and enter your workspace address: '.$tenant->slug.'.',
                ], $tenant->url('auth/Login.html?email='.rawurlencode((string) $tenant->email)), 'Sign in'));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function call(string $command, array $args): void
    {
        if (Artisan::call($command, $args) !== 0) {
            throw new \RuntimeException($command.' failed: '.trim(Artisan::output()));
        }
    }

    private function admin(Tenant $tenant): void
    {
        if (! $tenant->email || User::where('email', $tenant->email)->exists()) {
            return;
        }
        $hash = $tenant->data['password_hash'] ?? null; // chosen on the sign-up page
        $user = User::create(['name' => ($tenant->data['admin_name'] ?? null) ?: 'Administrator', 'email' => $tenant->email, 'phone' => $tenant->data['mobile'] ?? null,
            'status' => $hash ? 'active' : 'invited', 'password' => $hash]);
        $user->assignRole('admin');
        if ($hash) {
            $tenant->update(['data' => collect($tenant->data)->except('password_hash')->all()]); // never kept centrally

            return;
        }
        try {
            Password::broker()->sendResetLink(['email' => $tenant->email]);
        } catch (Throwable $e) {
            report($e); // the workspace still works; "Forgot password?" sends the link again
        }
    }
}
