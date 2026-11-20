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

        try {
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
            $progress && $progress('ready', 'Ready');
        } catch (Throwable $e) {
            $tenant->update(['status' => 'failed']);
            $tenant->log('failed', mb_substr($e->getMessage(), 0, 250));
            throw $e;
        }

        return $tenant;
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
        $user = User::create(['name' => ($tenant->data['admin_name'] ?? null) ?: 'Administrator', 'email' => $tenant->email, 'status' => 'invited']);
        $user->assignRole('admin');
        try {
            Password::broker()->sendResetLink(['email' => $tenant->email]);
        } catch (Throwable $e) {
            report($e); // the workspace still works; "Forgot password?" sends the link again
        }
    }
}
