<?php

namespace App\Models\Insights;

/** One real property (erf, portion or sectional unit), merged from every source. */
class Property extends InsightModel
{
    protected $table = 'ins_properties';

    protected function casts(): array
    {
        return ['sources' => 'array', 'lat' => 'float', 'lng' => 'float', 'municipal_value' => 'float', 'last_sale_price' => 'float', 'last_sale_date' => 'date'];
    }

    public function transfers(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Transfer::class, 'property_id')->orderByDesc('sale_date');
    }

    public function listings(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(MarketListing::class, 'property_id')->orderByDesc('listed_on');
    }

    public function valuations(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Valuation::class, 'property_id')->orderByDesc('roll_year');
    }

    public function scheme(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Scheme::class, 'scheme_id');
    }

    public function area(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Area::class, 'area_id');
    }

    /** Human label: "12 Oak Street, Garsfontein" or "Unit 4, Sunset Villas, Fourways". */
    public function label(): string
    {
        $scheme = $this->scheme_id ? $this->scheme?->name : null;
        $main = $this->address ?: trim(($this->street_number ? $this->street_number.' ' : '').($this->street ?? ''));
        if ($scheme) {
            $main = trim(($this->unit ? 'Unit '.$this->unit.', ' : '').$scheme);
        }
        if (! $main && $this->erf) {
            $main = 'Erf '.$this->erf.($this->township ? ' '.$this->township : '');
        }

        return trim(($main ?: 'Property #'.$this->id).($this->suburb && ! str_contains((string) $main, (string) $this->suburb) ? ', '.$this->suburb : ''), ', ');
    }

    /** Years the current owner has held it (from the last recorded sale). */
    public function ownedYears(): ?float
    {
        return $this->last_sale_date ? round($this->last_sale_date->diffInDays(now()) / 365.25, 1) : null;
    }
}
