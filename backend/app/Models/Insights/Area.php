<?php

namespace App\Models\Insights;

/** Suburb, ward, police precinct or municipality, with its outline. */
class Area extends InsightModel
{
    protected $table = 'ins_areas';

    protected function casts(): array
    {
        return ['bbox' => 'array', 'lat' => 'float', 'lng' => 'float'];
    }
}
