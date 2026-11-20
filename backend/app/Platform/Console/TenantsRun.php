<?php

namespace App\Platform\Console;

use App\Platform\Tenancy;
use Illuminate\Support\Facades\Artisan;
use Throwable;

/** Run an artisan command once in every agency, e.g. tenants:run "morena:daily". One agency failing doesn't stop the rest. */
class TenantsRun extends TenantCommands
{
    protected $signature = 'tenants:run {line : The command, in quotes} {--tenant=* : Only these workspace slugs}';

    protected $description = 'Run an artisan command in each agency workspace';

    public function handle(Tenancy $tenancy): int
    {
        $failed = 0;
        foreach ($this->tenants()->cursor() as $tenant) {
            try {
                $code = $tenancy->run($tenant, fn () => Artisan::call($this->argument('line')));
                $out = trim(Artisan::output());
                $code === 0 ? $this->info('OK  '.$tenant->slug) : $this->error('ERR '.$tenant->slug.' (exit '.$code.')');
                $failed += $code === 0 ? 0 : 1;
                $out !== '' && $this->line(preg_replace('/^/m', '    ', $out));
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error('ERR '.$tenant->slug.': '.$e->getMessage());
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
