<?php

namespace App\Platform\Console;

use App\Console\Commands\Deploy;
use Illuminate\Support\Facades\Artisan;
use Throwable;

/**
 * Deploy/update for the platform (cPanel temporary cron, like morena:deploy):
 *   php artisan crm:deploy
 * Checks the release is fully extracted, migrates the central database, then every agency database in turn.
 * Without PLATFORM_ENABLED it is the same as morena:deploy.
 */
class PlatformDeploy extends Deploy
{
    protected $signature = 'crm:deploy {--admin-email=} {--admin-name=Administrator}';

    protected $description = 'Deploy: central + every agency database, storage link, caches';

    public function handle(): int
    {
        if (! config('platform.enabled')) {
            return parent::handle();
        }
        $this->line('== Platform deploy '.now()->toDateTimeString().' ('.app()->environment().') ==');
        if (! $this->releaseComplete()) {
            return self::FAILURE;
        }
        try {
            $this->step('Central database', fn () => Artisan::call('migrate', ['--database' => 'central', '--path' => 'database/migrations/central', '--force' => true]));
            $this->step('Agency databases', fn () => Artisan::call('tenants:migrate'));
            $this->linkStorage();
            $this->step('Clear old caches', fn () => Artisan::call('optimize:clear'));
            if (app()->isProduction()) {
                $this->step('Cache config, routes and views', fn () => Artisan::call('optimize'));
            }
        } catch (Throwable $e) {
            $this->error('FAILED: '.$e->getMessage());
            report($e);

            return self::FAILURE;
        }
        $this->info('== Done ==');

        return self::SUCCESS;
    }
}
