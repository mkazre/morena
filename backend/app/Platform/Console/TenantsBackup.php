<?php

namespace App\Platform\Console;

use App\Platform\Backups;
use Throwable;

/** Nightly: back up every agency's database to the backups disk and keep 30 days. */
class TenantsBackup extends TenantCommands
{
    protected $signature = 'tenants:backup {--tenant=*} {--keep=30 : Days of backups to keep}';

    protected $description = 'Back up each agency database (gzipped SQL) and prune old backups';

    public function handle(Backups $backups): int
    {
        $failed = 0;
        foreach ($this->tenants()->cursor() as $tenant) {
            try {
                [$path, $size] = $backups->backup($tenant);
                $pruned = $backups->prune($tenant, (int) $this->option('keep'));
                $this->info(sprintf('OK  %-24s %s (%d KB)%s', $tenant->slug, $path, $size / 1024, $pruned ? " · {$pruned} old removed" : ''));
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $tenant->log('backup.failed', mb_substr($e->getMessage(), 0, 250));
                $this->error('ERR '.$tenant->slug.': '.$e->getMessage());
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
