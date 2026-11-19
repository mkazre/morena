<?php

namespace App\Services\Insights;

use App\Models\Deal;
use App\Models\Insights\Connector;
use App\Models\Insights\MarketListing;
use App\Models\Insights\Transfer;
use App\Models\Listing;
use App\Models\Rental;

/**
 * Feeds this CRM's own sales, listings and achieved rents into Property Insights — our equivalent of LOOM's industry
 * data-sharing agreement. Runs on every save (observers) and in full nightly. Never copies people's names, ID numbers
 * or contact details: only the property, prices and dates.
 */
class CrmSync
{
    public function __construct(private PropertyResolver $resolver) {}

    public static function agencyKey(): string
    {
        return (string) config('insights.agency_key', 'own');
    }

    public function all(): array
    {
        $n = ['listings' => 0, 'sales' => 0, 'rentals' => 0];
        Listing::query()->orderBy('id')->each(function (Listing $l) use (&$n) { $this->listing($l) && $n['listings']++; });
        Deal::with('listing')->where('status', 'closed')->orderBy('id')->each(function (Deal $d) use (&$n) { $this->deal($d) && $n['sales']++; });
        Rental::query()->orderBy('id')->each(function (Rental $r) use (&$n) { $this->rental($r) && $n['rentals']++; });
        Connector::for('crm')->mark('ok', $n['listings'].' listings, '.$n['sales'].' sales, '.$n['rentals'].' rentals', array_sum($n));

        return $n;
    }

    public function listing(Listing $l): bool
    {
        if (! $l->suburb && ! $l->address) {
            return false;
        }
        $p = $this->resolver->resolve([
            'address' => $l->address ?: (preg_match('/^\d+\s/', (string) $l->title) ? $l->title : null),
            'suburb' => $l->suburb, 'town' => $l->town, 'erf' => $l->erf, 'scheme' => $l->scheme, 'unit' => $l->unit,
            'lat' => $l->lat, 'lng' => $l->lng, 'geo_source' => $l->lat ? 'manual' : null,
            'floor_m2' => $l->floor_m2, 'land_m2' => $l->land_m2, 'beds' => $l->beds, 'baths' => $l->baths, 'property_type' => $l->property_type,
        ], 'crm', 'listing:'.$l->id);
        if ($l->insight_property_id !== $p->id) {
            Listing::withoutEvents(fn () => $l->forceFill(['insight_property_id' => $p->id])->saveQuietly());
        }
        $m = MarketListing::firstOrNew(['source' => 'crm', 'source_ref' => 'listing:'.$l->id]);
        $price = (float) $l->price;
        if ($m->exists && $m->asking_price && abs($m->asking_price - $price) > 0.5) {
            $m->price_changes = $m->price_changes + 1;
        }
        $sold = $l->status === 'sold';
        $deal = $sold ? $l->deals()->where('status', 'closed')->latest('closed_at')->first() : null;
        $m->fill([
            'property_id' => $p->id, 'listing_type' => 'sale', 'asking_price' => $price, 'first_price' => $m->first_price ?? $price,
            'listed_on' => $l->listed_at?->toDateString() ?? $l->created_at?->toDateString(),
            'status' => $l->status, 'closed_on' => $deal?->closed_at?->toDateString(), 'achieved_price' => $deal ? (float) $deal->sale_value : null,
            'beds' => $l->beds, 'baths' => $l->baths, 'property_type' => $l->property_type, 'agency_key' => self::agencyKey(),
            'photo_url' => null,
        ])->save();

        return true;
    }

    public function deal(Deal $d): bool
    {
        if ($d->status !== 'closed' || ! $d->sale_value) {
            Transfer::where('source', 'crm')->where('source_ref', 'deal:'.$d->id)->delete(); // reopened / lost

            return false;
        }
        $l = $d->listing;
        $p = $l && $l->insight_property_id ? \App\Models\Insights\Property::find($l->insight_property_id) : null;
        if (! $p) {
            $p = $this->resolver->resolve([
                'address' => $l?->address ?: $d->property_title, 'suburb' => $l?->suburb, 'town' => $l?->town, 'erf' => $l?->erf,
                'scheme' => $l?->scheme, 'unit' => $l?->unit, 'lat' => $l?->lat, 'lng' => $l?->lng,
                'beds' => $l?->beds, 'baths' => $l?->baths, 'property_type' => $l?->property_type, 'floor_m2' => $l?->floor_m2, 'land_m2' => $l?->land_m2,
            ], 'crm', 'deal:'.$d->id);
        }
        $date = $d->registration_date ?? $d->closed_at ?? $d->updated_at;
        $kind = fn ($t) => ['individual' => 'natural', 'natural' => 'natural', 'company' => 'company', 'trust' => 'trust'][$t ?? 'individual'] ?? null;
        Transfer::updateOrCreate(['source' => 'crm', 'source_ref' => 'deal:'.$d->id], [
            'property_id' => $p->id, 'sale_date' => $date->toDateString(), 'registration_date' => $d->registration_date?->toDateString(),
            'price' => (float) $d->sale_value, 'buyer_type' => $kind($d->buyer_type), 'seller_type' => $kind($d->seller_type),
            'agency_key' => self::agencyKey(), 'confidence' => $d->registration_date ? 95 : 85,
        ]);
        $this->refreshLastSale($p);
        if ($l) {
            $this->listing($l->fresh()); // sold date, achieved price and days on market on the listing record
        }

        return true;
    }

    public function rental(Rental $r): bool
    {
        if (! $r->property_address || ! (float) $r->monthly_rent) {
            return false;
        }
        $l = $r->listing;
        $p = $this->resolver->resolve([
            'address' => $r->property_address, 'unit' => $r->unit, 'suburb' => $l?->suburb, 'lat' => $r->lat ?? $l?->lat, 'lng' => $r->lng ?? $l?->lng,
            'beds' => $l?->beds, 'baths' => $l?->baths, 'property_type' => $l?->property_type,
        ], 'crm', 'rental:'.$r->id);
        if ($r->insight_property_id !== $p->id) {
            Rental::withoutEvents(fn () => $r->forceFill(['insight_property_id' => $p->id])->saveQuietly());
        }
        $status = ['active' => 'let', 'ended' => 'let', 'open' => 'active', 'lost' => 'withdrawn'][$r->status] ?? 'active';
        MarketListing::updateOrCreate(['source' => 'crm', 'source_ref' => 'rental:'.$r->id], [
            'property_id' => $p->id, 'listing_type' => 'rental', 'asking_price' => (float) $r->monthly_rent, 'first_price' => (float) $r->monthly_rent,
            'listed_on' => $r->created_at?->toDateString(), 'closed_on' => $r->lease_start?->toDateString(), 'status' => $status,
            'achieved_price' => in_array($status, ['let'], true) ? (float) $r->monthly_rent : null,
            'beds' => $l?->beds, 'baths' => $l?->baths, 'property_type' => $l?->property_type, 'agency_key' => self::agencyKey(),
        ]);

        return true;
    }

    public function refreshLastSale(\App\Models\Insights\Property $p): void
    {
        $last = Transfer::where('property_id', $p->id)->orderByDesc('sale_date')->first();
        $p->forceFill(['last_sale_date' => $last?->sale_date?->toDateString(), 'last_sale_price' => $last?->price, 'owner_type' => $last?->buyer_type ?? $p->owner_type])->save();
    }

    /** Called from model observers — Insights must never break saving a listing or deal. */
    public static function quietly(callable $fn): void
    {
        try {
            $fn(app(self::class));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
