<?php

namespace App\Models\Insights;

/** A school from the DBE masterlist. */
class School extends InsightModel
{
    protected $table = 'ins_schools';

    protected function casts(): array
    {
        return ['no_fee' => 'boolean', 'lat' => 'float', 'lng' => 'float'];
    }
}
