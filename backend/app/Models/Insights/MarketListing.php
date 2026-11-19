<?php

namespace App\Models\Insights;

/** A listing seen in the market (own, pooled or portal feed). */
class MarketListing extends InsightModel
{
    protected $table = 'ins_listings';

    protected function casts(): array
    {
        return ['listed_on' => 'date', 'closed_on' => 'date', 'asking_price' => 'float', 'first_price' => 'float', 'achieved_price' => 'float'];
    }

    public function property(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Property::class, 'property_id');
    }
}
