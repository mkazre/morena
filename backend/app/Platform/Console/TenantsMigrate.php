<?php

namespace App\Platform\Console;

use App\Platform\Tenancy;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Support\Facades\Artisan;
use Throwable;

/** Bring every agency database up to date: migrations, then reference data (new roles, accounts, folders). */
class TenantsMigrate extends TenantCommands
{
    protected $signature = 'tenants:migrate {--tenant=* : Only these workspace slugs} {--central : Migrate the central database first}';

    protected $description = 'Migrate the central database and each agency database';

    public function handle(Tenancy $tenancy): int
    {
        if ($this->option('central')) {
            Artisan::call('migrate', ['--database' => 'central', '--path' => 'database/migrations/central', '--force' => true]);
            $this->info('OK  central');
        }
        $failed = 0;
        foreach ($this->tenants()->cursor() as $tenant) {
            try {
                $tenancy->run($tenant, function () {
                    Artisan::call('migrate', ['--force' => true]);
                    Artisan::call('db:seed', ['--class' => ReferenceDataSeeder::class, '--force' => true]);
                });
                $tenant->log('migrated', 'Database updated');
                $this->info('OK  '.$tenant->slug);
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error('ERR '.$tenant->slug.': '.$e->getMessage());
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
