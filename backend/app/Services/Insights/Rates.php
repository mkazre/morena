<?php

namespace App\Services\Insights;

use App\Models\Insights\Connector;
use App\Models\Insights\Rate;
use Illuminate\Support\Facades\Http;

/** Prime and repo rate from the SA Reserve Bank's public web API (daily). Admins can also capture a change by hand. */
class Rates
{
    public const URL = 'https://custom.resbank.co.za/SarbWebApi/WebIndicators/HomePageRates';

    public function fetch(): ?Rate
    {
        $c = Connector::for('sarb');
        if (! $c->enabled) {
            return null;
        }
        $rows = rescue(fn () => Http::withHeaders(['User-Agent' => config('insights.user_agent'), 'Accept' => 'application/json'])->timeout(15)
            ->get(self::URL)->throw()->json(), null, report: false);
        if (! is_array($rows)) {
            $c->mark('error', 'The Reserve Bank site did not answer — the last known rate is still used.');

            return null;
        }
        $find = fn (string $needle) => collect($rows)->first(fn ($r) => str_contains(mb_strtolower((string) ($r['Name'] ?? $r['name'] ?? '')), $needle));
        $prime = $find('prime');
        $repo = $find('policy rate') ?? $find('repo'); // the SARB lists the repo rate as "SARB Policy Rate"
        if (! $prime) {
            $c->mark('error', 'The Reserve Bank answer had no prime rate.');

            return null;
        }
        $date = $prime['Date'] ?? $prime['date'] ?? now()->toDateString();
        $rate = Rate::updateOrCreate(['effective_on' => substr((string) $date, 0, 10)], [
            'prime' => (float) ($prime['Value'] ?? $prime['value']), 'repo' => $repo ? (float) ($repo['Value'] ?? $repo['value']) : null, 'source' => 'sarb',
        ]);
        $c->mark('ok', 'Prime '.$rate->prime.'%'.($rate->repo ? ', repo '.$rate->repo.'%' : ''), Rate::count());

        return $rate;
    }
}
