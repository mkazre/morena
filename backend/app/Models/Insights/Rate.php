<?php

namespace App\Models\Insights;

/** Prime / repo rate history. */
class Rate extends InsightModel
{
    protected $table = 'ins_rates';

    protected function casts(): array
    {
        return ['effective_on' => 'date', 'prime' => 'float', 'repo' => 'float'];
    }

    /** Current prime rate (falls back to config when nothing has been fetched yet). */
    public static function prime(): float
    {
        return (float) (static::latest('effective_on')->value('prime') ?? config('morena.prime_rate', 10.5));
    }
}
