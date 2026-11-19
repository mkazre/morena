<?php

namespace App\Models\Insights;

/** A municipal valuation roll entry. */
class Valuation extends InsightModel
{
    protected $table = 'ins_valuations';

    protected function casts(): array
    {
        return ['market_value' => 'float'];
    }
}
