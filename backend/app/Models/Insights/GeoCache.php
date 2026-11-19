<?php

namespace App\Models\Insights;

/** Cached OpenStreetMap answers. */
class GeoCache extends InsightModel
{
    protected $table = 'ins_geo_cache';

    protected function casts(): array
    {
        return ['result' => 'array', 'fetched_at' => 'datetime'];
    }

    public $timestamps = false;
}
