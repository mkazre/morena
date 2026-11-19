<?php

namespace App\Models\Insights;

/** A nearby place from OpenStreetMap. */
class Amenity extends InsightModel
{
    protected $table = 'ins_amenities';

    protected function casts(): array
    {
        return ['lat' => 'float', 'lng' => 'float'];
    }
}
