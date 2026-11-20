<?php

namespace App\Platform\Console;

use App\Platform\Tenancy;
use App\Services\FileStore;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Nightly: measure each agency's file storage (its tenants/{id}/ folder) for the storage limit and the console. */
class TenantsUsage extends TenantCommands
{
    protected $signature = 'tenants:usage {--tenant=*}';

    protected $description = 'Measure storage used by each agency';

    public function handle(Tenancy $tenancy): int
    {
        foreach ($this->tenants()->cursor() as $tenant) {
            try {
                $bytes = $tenancy->run($tenant, function () {
                    $sum = 0;
                    foreach (Storage::listContents('', true) as $item) {
                        $sum += $item->isFile() ? (int) $item->fileSize() : 0;
                    }

                    return $sum;
                });
                $tenant->update(['usage' => array_merge($tenant->usage ?? [], ['storage_bytes' => $bytes, 'measured_at' => now()->toIso8601String()])]);
                $this->info(sprintf('OK  %s %.1f MB', $tenant->slug, $bytes / 1024 ** 2));
            } catch (Throwable $e) {
                report($e);
                $this->error('ERR '.$tenant->slug.': '.$e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
