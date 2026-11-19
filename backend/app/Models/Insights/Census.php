<?php

namespace App\Models\Insights;

/** Census figures for a municipality or ward. */
class Census extends InsightModel
{
    protected $table = 'ins_census';

    protected function casts(): array
    {
        return ['data' => 'array'];
    }
}
