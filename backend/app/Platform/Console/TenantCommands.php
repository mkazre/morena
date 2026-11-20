<?php

namespace App\Platform\Console;

use App\Platform\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/** Shared bits for the tenants:* commands. */
abstract class TenantCommands extends Command
{
    /** Agencies with a working database (optionally only the --tenant=slug ones). */
    protected function tenants(): Builder
    {
        $only = (array) ($this->hasOption('tenant') ? $this->option('tenant') : []);

        return Tenant::query()->whereNotNull('provisioned_at')->whereNotIn('status', ['cancelled', 'failed', 'provisioning'])
            ->when($only, fn ($q) => $q->whereIn('slug', $only))->orderBy('slug');
    }
}
