<?php

namespace App\Models\Insights;

/** Sectional title scheme or estate. */
class Scheme extends InsightModel
{
    protected $table = 'ins_schemes';

    protected function casts(): array
    {
        return ['lat' => 'float', 'lng' => 'float'];
    }

    public function properties(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Property::class, 'scheme_id');
    }
}
