<?php

namespace App\Models\Insights;

/** A sale / registered transfer. */
class Transfer extends InsightModel
{
    protected $table = 'ins_transfers';

    protected function casts(): array
    {
        return ['sale_date' => 'date', 'registration_date' => 'date', 'price' => 'float', 'bond_amount' => 'float'];
    }

    public function property(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Property::class, 'property_id');
    }
}
