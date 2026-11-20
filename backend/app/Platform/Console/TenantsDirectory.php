<?php

namespace App\Platform\Console;

use App\Models\User;
use App\Platform\Tenancy;
use Illuminate\Support\Facades\DB;

/** Rebuild the hashed email → workspace directory used by "find my workspace" (it is normally kept up to date live). */
class TenantsDirectory extends TenantCommands
{
    protected $signature = 'tenants:directory {--tenant=*}';

    protected $description = 'Rebuild the find-my-workspace directory';

    public function handle(Tenancy $tenancy): int
    {
        foreach ($this->tenants()->cursor() as $tenant) {
            $hashes = $tenancy->run($tenant, fn () => User::pluck('email')->map(fn ($e) => hash('sha256', strtolower($e)))->all());
            DB::connection('central')->transaction(function () use ($tenant, $hashes) {
                DB::connection('central')->table('workspace_users')->where('tenant_id', $tenant->id)->delete();
                DB::connection('central')->table('workspace_users')->insertOrIgnore(array_map(fn ($h) => ['email_hash' => $h, 'tenant_id' => $tenant->id], $hashes));
            });
            $this->info('OK  '.$tenant->slug.' ('.count($hashes).' people)');
        }

        return self::SUCCESS;
    }
}
