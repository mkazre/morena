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
                $usage = $tenancy->run($tenant, function () {
                    $sum = 0;
                    foreach (Storage::listContents('', true) as $item) {
                        $sum += $item->isFile() ? (int) $item->fileSize() : 0;
                    }

                    return ['storage_bytes' => $sum] + self::activity();
                });
                $tenant->update(['usage' => array_merge($tenant->usage ?? [], $usage, ['measured_at' => now()->toIso8601String()])]);
                $this->info(sprintf('OK  %s %.1f MB', $tenant->slug, $usage['storage_bytes'] / 1024 ** 2));
            } catch (Throwable $e) {
                report($e);
                $this->error('ERR '.$tenant->slug.': '.$e->getMessage());
            }
        }

        return self::SUCCESS;
    }

    /** Inside an agency: how many people use it and how much they have captured. */
    public static function activity(): array
    {
        $staff = \App\Models\User::where('status', '!=', 'suspended')->whereDoesntHave('roles', fn ($q) => $q->whereIn('name', ['landlord', 'tenant']));

        return ['users' => (clone $staff)->count(), 'active_30d' => (clone $staff)->where('last_login_at', '>=', now()->subDays(30))->count(),
            'last_login_at' => ($last = (clone $staff)->max('last_login_at')) ? \Illuminate\Support\Carbon::parse($last)->toIso8601String() : null,
            'listings' => \App\Models\Listing::count(), 'deals' => \App\Models\Deal::count(), 'leads' => \App\Models\Lead::count()];
    }
}
