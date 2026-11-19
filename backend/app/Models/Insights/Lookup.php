<?php

namespace App\Models\Insights;

/** A paid data lookup (audit + credits). */
class Lookup extends InsightModel
{
    protected $table = 'ins_lookups';

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'cost' => 'float'];
    }

    public $timestamps = false;
}
