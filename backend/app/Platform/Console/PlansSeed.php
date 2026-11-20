<?php

namespace App\Platform\Console;

use App\Platform\Models\Plan;
use Illuminate\Console\Command;

class PlansSeed extends Command
{
    protected $signature = 'plans:seed';

    protected $description = 'Create or refresh the starting packages (Starter, Growth, Pro, Enterprise)';

    public function handle(): int
    {
        Plan::seedDefaults();
        $this->table(['Key', 'Name', 'Monthly', 'Modules'], Plan::orderBy('sort')->get()->map(fn ($p) => [$p->key, $p->name, 'R '.number_format($p->price_monthly / 100), implode(', ', $p->modules)]));

        return self::SUCCESS;
    }
}
