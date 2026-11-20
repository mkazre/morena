<?php

namespace App\Platform\Console;

use App\Platform\Models\Tenant;
use Illuminate\Console\Command;

class TenantsList extends Command
{
    protected $signature = 'tenants:list';

    protected $description = 'List agency workspaces';

    public function handle(): int
    {
        $this->table(['Address', 'Agency', 'Status', 'Database', 'Trial ends', 'Created'], Tenant::orderBy('slug')->get()->map(fn ($t) => [
            $t->host(), $t->name, $t->status, $t->database, $t->trial_ends_at?->toDateString(), $t->created_at->toDateString(),
        ]));

        return self::SUCCESS;
    }
}
