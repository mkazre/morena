<?php

namespace App\Console\Commands;

use App\Services\Insights\CrmSync;
use App\Services\Insights\Rates;
use App\Services\Insights\Watches;
use Illuminate\Console\Command;

/** Nightly: re-sync the CRM's own sales/listings/rentals, fetch the Reserve Bank rates, and (Mondays) send farming-area updates. */
class InsightsDaily extends Command
{
    protected $signature = 'insights:daily {--watches : send the weekly farming-area emails now}';

    protected $description = 'Property Insights nightly sync, rates and weekly area watch emails';

    public function handle(CrmSync $sync, Rates $rates, Watches $watches): int
    {
        $n = $sync->all();
        $this->info("CRM sync: {$n['listings']} listings, {$n['sales']} sales, {$n['rentals']} rentals.");
        $rate = $rates->fetch();
        $this->info($rate ? "Prime {$rate->prime}%" : 'Rates: not fetched (kept last known).');
        if ($this->option('watches') || now()->isMonday()) {
            $this->info('Area watch emails sent: '.$watches->sendDue());
        }

        return self::SUCCESS;
    }
}
