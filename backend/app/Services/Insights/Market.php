<?php

namespace App\Services\Insights;

use App\Models\Insights\Area;
use App\Models\Insights\Census;
use App\Models\Insights\Crime;
use App\Models\Insights\MarketListing;
use App\Models\Insights\Property;
use App\Models\Insights\Rate;
use App\Models\Insights\Transfer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The analytics behind every report: area statistics and trends, comparable sales, the automated valuation model,
 * market share, rental yields, safety and demographics. Pure reads — safe to call from any page.
 */
class Market
{
    /**
     * A "scope" says which properties count:
     *   ['suburb' => 'Garsfontein'] | ['scheme_id' => 5] | ['area_id' => 9] | ['lat' => …, 'lng' => …, 'km' => 1.5] | ['street' => 'Oak Street', 'suburb' => …]
     */
    public function properties(array $scope): Builder
    {
        $q = Property::query();
        if (isset($scope['scheme_id'])) {
            return $q->where('scheme_id', $scope['scheme_id']);
        }
        if (isset($scope['area_id'])) {
            $area = Area::find($scope['area_id']);

            return $q->where(fn ($w) => $w->where('area_id', $scope['area_id'])->when($area?->kind === 'suburb', fn ($x) => $x->orWhere('suburb', $area->name)));
        }
        if (isset($scope['lat'], $scope['lng'])) {
            [$a, $b, $c, $d] = Geo::box((float) $scope['lat'], (float) $scope['lng'], (float) ($scope['km'] ?? 1.5));

            return $q->whereBetween('lat', [$a, $b])->whereBetween('lng', [$c, $d]);
        }
        if (isset($scope['street'])) {
            $q->where('street', 'like', '%'.$scope['street'].'%');
        }
        if (isset($scope['suburb'])) {
            $q->where('suburb', Geo::suburb($scope['suburb']));
        }
        if (isset($scope['property_type'])) {
            $q->where('property_type', $scope['property_type']);
        }

        return $q;
    }

    private function inRadius(Collection $rows, array $scope): Collection
    {
        if (! isset($scope['lat'], $scope['lng'])) {
            return $rows;
        }
        $km = (float) ($scope['km'] ?? 1.5);

        return $rows->filter(fn ($r) => $r->lat === null || Geo::km((float) $scope['lat'], (float) $scope['lng'], (float) $r->lat, (float) $r->lng) <= $km)->values();
    }

    /** Full statistics for an area, street, scheme or radius. */
    public function stats(array $scope, int $months = 36): array
    {
        $props = $this->inRadius($this->properties($scope)->get(), $scope);
        $ids = $props->pluck('id');
        $since = now()->subMonths($months)->startOfMonth();
        $sales = Transfer::whereIn('property_id', $ids)->where('sale_date', '>=', $since)->orderByDesc('sale_date')->get();
        $prices = $sales->pluck('price')->all();
        $byProp = $props->keyBy('id');

        // Price per m² where floor size is known.
        $perM2 = $sales->map(fn ($s) => ($f = $byProp[$s->property_id]->floor_m2 ?? null) ? $s->price / $f : null)->filter()->values()->all();

        // Quarterly median trend.
        $trend = $sales->groupBy(fn ($s) => $s->sale_date->year.'-Q'.$s->sale_date->quarter)->map(fn ($g, $q) => [
            'period' => $q, 'median' => Geo::median($g->pluck('price')->all()), 'count' => $g->count(),
        ])->sortKeys()->values();
        $first = $trend->first();
        $last = $trend->last();
        $growth = ($first && $last && $first['median'] && $trend->count() > 1) ? round(($last['median'] - $first['median']) / $first['median'] * 100, 1) : null;

        // Ownership periods (how long current owners have held) — LOOM's "ownership period" view.
        $held = $props->filter(fn ($p) => $p->last_sale_date)->map(fn ($p) => $p->last_sale_date->diffInDays(now()) / 365.25);
        $bands = ['0–2 years' => [0, 2], '2–5 years' => [2, 5], '5–10 years' => [5, 10], '10–15 years' => [10, 15], '15+ years' => [15, 200]];
        $ownership = collect($bands)->map(fn ($r, $label) => ['band' => $label, 'count' => $held->filter(fn ($y) => $y >= $r[0] && $y < $r[1])->count()])->values();

        // Listings: active stock, asking prices, days on market, reductions.
        $listings = MarketListing::whereIn('property_id', $ids)->where('listing_type', 'sale')->get();
        $active = $listings->where('status', 'active');
        $sold = $listings->whereNotNull('closed_on')->filter(fn ($l) => $l->listed_on);
        $dom = $sold->map(fn ($l) => $l->listed_on->diffInDays($l->closed_on))->filter(fn ($d) => $d >= 0)->all();
        $ratio = $sold->filter(fn ($l) => $l->achieved_price && $l->asking_price)->map(fn ($l) => $l->achieved_price / ($l->first_price ?: $l->asking_price) * 100)->all();

        // Rentals → gross yield.
        $rents = MarketListing::whereIn('property_id', $ids)->where('listing_type', 'rental')->where('listed_on', '>=', $since)->pluck('asking_price')->all();
        $medianRent = Geo::median($rents);
        $median = Geo::median($prices);

        return [
            'properties' => $props->count(),
            'sales' => $sales->count(),
            'median_price' => $median,
            'average_price' => $sales->count() ? round($sales->avg('price'), 2) : null,
            'low' => $sales->count() ? $sales->min('price') : null,
            'high' => $sales->count() ? $sales->max('price') : null,
            'p25' => Geo::percentile($prices, 25), 'p75' => Geo::percentile($prices, 75),
            'median_per_m2' => Geo::median($perM2),
            'growth_percent' => $growth,
            'trend' => $trend->all(),
            'turnover_percent' => $props->count() ? round($sales->where('sale_date', '>=', now()->subYear())->count() / $props->count() * 100, 1) : null,
            'avg_years_owned' => $held->count() ? round($held->avg(), 1) : null,
            'ownership' => $ownership->all(),
            'buyer_mix' => $sales->groupBy(fn ($s) => $s->buyer_type ?? 'unknown')->map->count()->all(),
            'type_mix' => $props->groupBy(fn ($p) => $p->property_type ?? 'unknown')->map->count()->all(),
            'active_listings' => $active->count(),
            'median_asking' => Geo::median($active->pluck('asking_price')->all()),
            'median_days_on_market' => Geo::median($dom),
            'price_reductions_percent' => $listings->count() ? round($listings->where('price_changes', '>', 0)->count() / $listings->count() * 100, 1) : null,
            'sale_to_list_percent' => Geo::median($ratio) !== null ? round(Geo::median($ratio), 1) : null,
            'median_rent' => $medianRent,
            'gross_yield_percent' => ($medianRent && $median) ? round($medianRent * 12 / $median * 100, 1) : null,
            'recent_sales' => $sales->take(25)->map(fn ($s) => $this->saleRow($s, $byProp[$s->property_id] ?? null))->values()->all(),
            'heat' => $this->heat($sales, $byProp),
        ];
    }

    private function saleRow(Transfer $s, ?Property $p): array
    {
        return ['date' => $s->sale_date->toDateString(), 'price' => $s->price, 'property' => $p?->label(), 'property_id' => $s->property_id,
            'type' => $p?->property_type, 'beds' => $p?->beds, 'floor_m2' => $p?->floor_m2, 'land_m2' => $p?->land_m2,
            'lat' => $p?->lat, 'lng' => $p?->lng, 'buyer_type' => $s->buyer_type, 'source' => $s->source];
    }

    /** Points for the heatmap: [lng, lat, weight] where weight is the sale price relative to the area median. */
    private function heat(Collection $sales, Collection $byProp): array
    {
        $median = Geo::median($sales->pluck('price')->all()) ?: 1;

        return $sales->map(function ($s) use ($byProp, $median) {
            $p = $byProp[$s->property_id] ?? null;

            return $p && $p->lat ? [(float) $p->lng, (float) $p->lat, round(min($s->price / $median, 3), 2)] : null;
        })->filter()->values()->all();
    }

    /**
     * Comparable sales for a subject property: near (widening rings), recent, same type, similar size.
     * Each comparable carries a similarity weight and a time/size-adjusted price.
     */
    public function comparables(array $subject): Collection
    {
        $cfg = config('insights.avm');
        $since = now()->subMonths($cfg['months']);
        $type = $subject['property_type'] ?? null;
        $lat = $subject['lat'] ?? null;
        $lng = $subject['lng'] ?? null;
        $index = $this->areaIndex($subject);

        $query = fn () => Transfer::query()->where('sale_date', '>=', $since)->with('property.scheme')
            ->whereHas('property', function ($p) use ($subject, $type) {
                $p->when($type, fn ($q) => $q->where('property_type', $type));
                if (! empty($subject['exclude_id'])) {
                    $p->where('id', '!=', $subject['exclude_id']);
                }
            });

        $comps = collect();
        if ($lat !== null && $lng !== null) {
            for ($km = $cfg['radius_km']; $km <= $cfg['max_radius_km'] && $comps->count() < $cfg['min_comps'] * 2; $km *= 2) {
                [$a, $b, $c, $d] = Geo::box($lat, $lng, $km);
                $comps = $query()->whereHas('property', fn ($p) => $p->whereBetween('lat', [$a, $b])->whereBetween('lng', [$c, $d]))->get()
                    ->filter(fn ($t) => Geo::km($lat, $lng, $t->property->lat, $t->property->lng) <= $km)->values();
            }
        }
        if ($comps->count() < $cfg['min_comps'] && ! empty($subject['scheme_id'])) {
            $comps = $query()->whereHas('property', fn ($p) => $p->where('scheme_id', $subject['scheme_id']))->get();
        }
        if ($comps->count() < $cfg['min_comps'] && ! empty($subject['suburb'])) {
            $comps = $query()->whereHas('property', fn ($p) => $p->where('suburb', Geo::suburb($subject['suburb'])))->get();
        }

        return $comps->map(function (Transfer $t) use ($subject, $lat, $lng, $index) {
            $p = $t->property;
            $months = $t->sale_date->diffInDays(now()) / 30.44;
            $timeAdj = (1 + $index) ** ($months / 12);
            $price = $t->price * $timeAdj;
            // Size adjustment: scale by floor area (dampened — big homes don't cost proportionally more).
            if (! empty($subject['floor_m2']) && $p->floor_m2) {
                $price *= ($subject['floor_m2'] / $p->floor_m2) ** 0.7;
            } elseif (! empty($subject['beds']) && $p->beds) {
                $price *= 1 + 0.08 * ($subject['beds'] - $p->beds);
            }
            $dist = ($lat !== null && $p->lat !== null) ? Geo::km($lat, $lng, $p->lat, $p->lng) : null;
            $w = 1.0;
            $w *= $dist !== null ? 1 / (1 + $dist) : 0.5;
            $w *= 1 / (1 + $months / 12);
            if (! empty($subject['scheme_id']) && $p->scheme_id === (int) $subject['scheme_id']) {
                $w *= 2;
            }
            if (! empty($subject['beds']) && $p->beds) {
                $w *= 1 / (1 + abs($subject['beds'] - $p->beds) * 0.5);
            }

            return ['transfer_id' => $t->id, 'property_id' => $p->id, 'property' => $p->label(), 'date' => $t->sale_date->toDateString(), 'price' => $t->price,
                'adjusted' => round($price, -3), 'km' => $dist !== null ? round($dist, 2) : null, 'beds' => $p->beds, 'baths' => $p->baths,
                'floor_m2' => $p->floor_m2, 'land_m2' => $p->land_m2, 'type' => $p->property_type, 'lat' => $p->lat, 'lng' => $p->lng, 'weight' => $w];
        })->sortByDesc('weight')->take(config('insights.avm.max_comps'))->values();
    }

    /** Annual price growth for the area (own sales, else the configured national default). */
    public function areaIndex(array $subject): float
    {
        if (! empty($subject['suburb'])) {
            $sales = Transfer::where('sale_date', '>=', now()->subYears(4))
                ->whereHas('property', fn ($p) => $p->where('suburb', Geo::suburb($subject['suburb'])))->get(['sale_date', 'price']);
            $old = Geo::median($sales->filter(fn ($s) => $s->sale_date < now()->subYears(2))->pluck('price')->all());
            $new = Geo::median($sales->filter(fn ($s) => $s->sale_date >= now()->subYears(2))->pluck('price')->all());
            if ($old && $new && $sales->count() >= 12) {
                return max(-0.1, min(0.15, ($new / $old) ** (1 / 2) - 1));
            }
        }

        return (float) config('insights.avm.annual_growth');
    }

    /**
     * Automated valuation. Combines the weighted comparable estimate with the municipal value (scaled by how this
     * area's sales relate to their municipal values), then applies an optional condition adjustment from AI photo scoring.
     */
    public function valuation(array $subject, ?Property $property = null): array
    {
        $comps = $this->comparables($subject + ['exclude_id' => $property?->id]);
        $sum = $comps->sum('weight');
        $compValue = $sum > 0 ? $comps->sum(fn ($c) => $c['adjusted'] * $c['weight']) / $sum : null;

        // Municipal value, scaled by the area's sale-to-municipal-value ratio.
        $mv = $property?->municipal_value;
        $ratio = null;
        if ($mv && ! empty($subject['suburb'])) {
            $pairs = Transfer::where('sale_date', '>=', now()->subYears(3))->with('property:id,municipal_value')
                ->whereHas('property', fn ($p) => $p->where('suburb', Geo::suburb($subject['suburb']))->whereNotNull('municipal_value'))->get()
                ->map(fn ($t) => $t->property->municipal_value > 0 ? $t->price / $t->property->municipal_value : null)->filter()->all();
            $ratio = count($pairs) >= 3 ? Geo::median($pairs) : 1.0;
        }
        $mvValue = $mv ? $mv * ($ratio ?? 1.0) : null;

        $estimate = match (true) {
            $compValue && $mvValue => $compValue * 0.75 + $mvValue * 0.25,
            (bool) $compValue => $compValue,
            (bool) $mvValue => $mvValue,
            default => null,
        };
        $condition = $subject['condition_adjust'] ?? 0.0; // e.g. +0.05 for excellent condition (AI photo scoring)
        if ($estimate) {
            $estimate *= 1 + $condition;
        }

        // Confidence: more, closer, newer comparables that agree → tighter band.
        $n = $comps->count();
        $spread = $n >= 3 ? (Geo::percentile($comps->pluck('adjusted')->all(), 75) - Geo::percentile($comps->pluck('adjusted')->all(), 25)) / max($compValue ?: 1, 1) : 0.4;
        $score = max(10, min(95, (int) round(100 - $spread * 120 - max(0, 6 - $n) * 6 - ($mvValue ? 0 : 8))));
        $band = max(0.05, min(0.25, $spread / 2 + (95 - $score) / 400));

        return [
            'estimate' => $estimate ? round($estimate, -3) : null,
            'low' => $estimate ? round($estimate * (1 - $band), -3) : null,
            'high' => $estimate ? round($estimate * (1 + $band), -3) : null,
            'confidence' => $estimate ? $score : 0,
            'confidence_label' => ! $estimate ? 'Not enough data' : ($score >= 75 ? 'High' : ($score >= 50 ? 'Medium' : 'Low')),
            'comparable_value' => $compValue ? round($compValue, -3) : null,
            'municipal_value' => $mv, 'municipal_ratio' => $ratio ? round($ratio, 2) : null, 'municipal_based_value' => $mvValue ? round($mvValue, -3) : null,
            'condition_adjust_percent' => round($condition * 100, 1),
            'annual_growth_percent' => round($this->areaIndex($subject) * 100, 1),
            'comparables' => $comps->map(fn ($c) => array_diff_key($c, ['weight' => 1]) + ['weight' => round($c['weight'], 3)])->all(),
            'method' => 'Weighted comparable sales (distance, recency, size and type adjusted), blended with the municipal valuation scaled to this area\'s sale prices.',
        ];
    }

    /** Market share by agency over a period (pooled data: other agencies are anonymised). */
    public function share(array $scope, int $months = 12): array
    {
        $ids = $this->inRadius($this->properties($scope)->get(['id', 'lat', 'lng']), $scope)->pluck('id');
        $own = CrmSync::agencyKey();
        $since = now()->subMonths($months);
        $sales = Transfer::whereIn('property_id', $ids)->where('sale_date', '>=', $since)->get();
        $listings = MarketListing::whereIn('property_id', $ids)->where('listing_type', 'sale')->where(fn ($q) => $q->where('status', 'active')->orWhere('listed_on', '>=', $since))->get();
        $name = function ($key) use ($own) {
            static $map = [];
            if ($key === $own) {
                return 'You';
            }
            if ($key === null) {
                return 'Other / private';
            }

            return $map[$key] ??= 'Agency '.chr(65 + count($map));
        };
        $group = fn (Collection $rows, string $value) => $rows->groupBy(fn ($r) => $name($r->agency_key))->map(fn ($g, $who) => [
            'agency' => $who, 'count' => $g->count(), 'value' => round($g->sum($value), 2),
        ])->sortByDesc('count')->values();
        $s = $group($sales, 'price');
        $l = $group($listings, 'asking_price');

        return [
            'months' => $months, 'sales_total' => $sales->count(), 'listings_total' => $listings->count(),
            'sales' => $s->map(fn ($r) => $r + ['percent' => $sales->count() ? round($r['count'] / $sales->count() * 100, 1) : 0])->all(),
            'listings' => $l->map(fn ($r) => $r + ['percent' => $listings->count() ? round($r['count'] / $listings->count() * 100, 1) : 0])->all(),
            'own_sales_percent' => $sales->count() ? round($sales->where('agency_key', $own)->count() / $sales->count() * 100, 1) : 0,
            'monthly' => $sales->groupBy(fn ($t) => $t->sale_date->format('Y-m'))->map(fn ($g, $m) => ['month' => $m, 'count' => $g->count(), 'own' => $g->where('agency_key', $own)->count()])->sortKeys()->values()->all(),
        ];
    }

    /** Crime trend for the police precinct covering a point (or named like the suburb). */
    public function safety(?float $lat, ?float $lng, ?string $suburb): ?array
    {
        $precinct = null;
        if ($lat !== null) {
            foreach (Area::where('kind', 'precinct')->whereNotNull('geometry')->get(['id', 'name', 'bbox', 'geometry']) as $a) {
                $b = $a->bbox;
                if ($b && ($lng < $b[0] || $lat < $b[1] || $lng > $b[2] || $lat > $b[3])) {
                    continue;
                }
                if (Geo::inside($lat, $lng, json_decode((string) $a->geometry, true))) {
                    $precinct = $a->name;
                    break;
                }
            }
        }
        $precinct ??= $suburb && Crime::where('precinct', Geo::suburb($suburb))->exists() ? Geo::suburb($suburb) : null;
        $distance = null;
        if (! $precinct && $lat !== null) {
            // No precinct outlines loaded: use the nearest police station (station positions come with the SAPS data).
            [$a, $b, $c, $d] = Geo::box($lat, $lng, 12);
            $nearest = Area::where('kind', 'precinct')->whereNotNull('lat')->whereBetween('lat', [$a, $b])->whereBetween('lng', [$c, $d])->get(['name', 'lat', 'lng'])
                ->map(fn ($s) => ['name' => $s->name, 'km' => Geo::km($lat, $lng, $s->lat, $s->lng)])->sortBy('km')->first();
            if ($nearest) {
                $precinct = $nearest['name'];
                $distance = round($nearest['km'], 1);
            }
        }
        if (! $precinct) {
            return null;
        }
        $rows = Crime::where('precinct', $precinct)->get();
        $years = $rows->pluck('year')->unique()->sort()->values();
        // Subtotal lines ("… (part of aggravated robbery)", "… (total)") would count crimes twice.
        $all = $rows;
        $rows = $rows->reject(fn ($r) => str_contains($r->category, '(part of') || str_contains($r->category, '(total)'))->values();
        $series = $years->map(fn ($y) => ['year' => $y, 'total' => $rows->where('year', $y)->sum('count')])->values();
        $latest = $years->last();
        $prev = $years->count() > 1 ? $years[$years->count() - 2] : null;
        $groups = ['Crimes at homes' => ['burglary at residential', 'robbery at residential'],
            'Contact crime' => ['murder', 'assault', 'robbery with aggravating', 'common robbery', 'rape', 'sexual', 'kidnapping'],
            'Property crime' => ['burglary', 'theft', 'stock', 'malicious damage', 'arson'], 'Vehicle crime' => ['motor vehicle', 'carjack', 'hijack']];
        $byGroup = collect($groups)->map(function ($needles, $label) use ($rows, $all, $latest, $prev) {
            $rows = $label === 'Crimes at homes' ? $all : $rows; // house robbery is only listed as a part of aggravated robbery
            $match = fn ($r) => collect($needles)->contains(fn ($n) => str_contains(mb_strtolower($r->category), $n));
            $now = $rows->where('year', $latest)->filter($match)->sum('count');
            $before = $prev ? $rows->where('year', $prev)->filter($match)->sum('count') : null;

            return ['group' => $label, 'count' => $now, 'change_percent' => $before ? round(($now - $before) / $before * 100, 1) : null];
        })->values();
        $total = $series->last()['total'] ?? 0;
        $prevTotal = $prev ? ($series->firstWhere('year', $prev)['total'] ?? null) : null;

        return ['precinct' => $precinct, 'station_km' => $distance, 'latest_year' => $latest, 'total' => $total,
            'change_percent' => $prevTotal ? round(($total - $prevTotal) / $prevTotal * 100, 1) : null,
            'trend' => $series->all(), 'groups' => $byGroup->all(),
            'top' => $rows->where('year', $latest)->sortByDesc('count')->take(8)->map(fn ($r) => ['category' => $r->category, 'count' => $r->count])->values()->all()];
    }

    /** Census profile for the property's municipality / ward. */
    public function demographics(?string $municipality, ?string $ward = null): ?array
    {
        $row = ($ward ? Census::where('level', 'ward')->where('code', $ward)->first() : null)
            ?? ($municipality ? Census::where('name', 'like', '%'.preg_replace('/^(city of|city of the)\s+/i', '', $municipality).'%')->orderByRaw("level = 'municipality' desc")->first() : null);

        return $row ? ['level' => $row->level, 'name' => $row->name, 'year' => $row->year, 'data' => $row->data] : null;
    }

    /** SARS transfer duty on a purchase price (natural persons; brackets in config/morena.php). */
    public static function transferDuty(float $price): float
    {
        $duty = 0.0;
        foreach (config('morena.transfer_duty.brackets', []) as $b) {
            if ($price > $b['from']) {
                $duty = $b['base'] + ($price - $b['from']) * $b['rate'] / 100;
            }
        }

        return round($duty, 2);
    }

    /** Monthly bond repayment at prime (or a given rate). */
    public static function bond(float $amount, ?float $rate = null, int $years = 20): float
    {
        $r = ($rate ?? Rate::prime()) / 100 / 12;
        $n = $years * 12;

        return $r > 0 ? round($amount * $r / (1 - (1 + $r) ** -$n), 2) : round($amount / $n, 2);
    }
}
