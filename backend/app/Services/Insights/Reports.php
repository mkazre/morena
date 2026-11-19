<?php

namespace App\Services\Insights;

use App\Models\Insights\Area;
use App\Models\Insights\Property;
use App\Models\Insights\Rate;
use App\Models\Insights\Report;
use App\Models\Insights\Scheme;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Builds the five report types. A report stores a snapshot of its figures so a link shared with a client always shows
 * what the agent saw, and opens are counted.
 */
class Reports
{
    public function __construct(private Market $market, private Amenities $amenities, private Ai $ai) {}

    /** Figures for a property: its history, value estimate, the street and suburb around it, safety and amenities. */
    public function property(Property $p, array $opts = []): array
    {
        $p->loadMissing('transfers', 'valuations', 'scheme', 'listings');
        $subject = $this->subject($p) + array_filter(['condition_adjust' => $opts['condition_adjust'] ?? null]);
        $valuation = $this->market->valuation($subject, $p);
        $area = $p->scheme_id ? ['scheme_id' => $p->scheme_id] : ($p->suburb ? ['suburb' => $p->suburb] : ['lat' => $p->lat, 'lng' => $p->lng, 'km' => 1.5]);
        $street = $p->street ? $this->market->stats(['street' => $p->street, 'suburb' => $p->suburb], 60) : null;

        return [
            'subject' => $this->describe($p),
            'history' => $p->transfers->map(fn ($t) => ['date' => $t->sale_date->toDateString(), 'price' => $t->price, 'buyer_type' => $t->buyer_type, 'source' => $t->source])->values()->all(),
            'municipal' => $p->valuations->map(fn ($v) => ['year' => $v->roll_year, 'roll' => $v->roll_name, 'value' => $v->market_value, 'category' => $v->category])->values()->all(),
            'listings' => $p->listings->map(fn ($l) => ['type' => $l->listing_type, 'asking' => $l->asking_price, 'listed_on' => $l->listed_on?->toDateString(), 'status' => $l->status])->values()->all(),
            'owned_years' => $p->ownedYears(),
            'loom_valuation' => $p->sources['loom_valuation'] ?? null,
            'valuation' => $valuation,
            'stats' => $this->market->stats($area),
            'street' => $street && $street['sales'] ? $street : null,
            'safety' => $this->market->safety($p->lat, $p->lng, $p->suburb),
            'amenities' => $p->lat ? $this->amenities->near($p->lat, $p->lng, 2.0) : null,
            'demographics' => $this->market->demographics($p->municipality),
            'rates' => $this->rates($valuation['estimate'] ?? $p->last_sale_price),
        ];
    }

    public function area(array $scope, string $title): array
    {
        $stats = $this->market->stats($scope);
        $centre = $this->centre($scope, $stats);

        return [
            'subject' => ['title' => $title, 'scope' => $scope],
            'stats' => $stats,
            'share' => $this->market->share($scope),
            'safety' => $this->market->safety($centre[0], $centre[1], $scope['suburb'] ?? null),
            'amenities' => $centre[0] !== null ? $this->amenities->near($centre[0], $centre[1], 2.0) : null,
            'demographics' => $this->market->demographics($scope['municipality'] ?? null),
            'rates' => $this->rates($stats['median_price']),
            'geometry' => isset($scope['area_id']) ? json_decode((string) Area::find($scope['area_id'])?->geometry, true) : null,
        ];
    }

    public function scheme(Scheme $s): array
    {
        $stats = $this->market->stats(['scheme_id' => $s->id], 60);
        $units = Property::where('scheme_id', $s->id)->get()->sortBy(fn ($u) => [(int) $u->unit, (string) $u->unit])->values()
            ->map(fn ($u) => ['unit' => $u->unit, 'floor_m2' => $u->floor_m2, 'last_sale' => $u->last_sale_date?->toDateString(), 'price' => $u->last_sale_price,
                'municipal_value' => $u->municipal_value, 'owned_years' => $u->ownedYears(), 'property_id' => $u->id])->values()->all();

        return [
            'subject' => ['title' => $s->name, 'kind' => $s->kind, 'suburb' => $s->suburb, 'town' => $s->town, 'units' => $s->units ?? count($units), 'lat' => $s->lat, 'lng' => $s->lng],
            'stats' => $stats, 'units' => $units, 'share' => $this->market->share(['scheme_id' => $s->id], 36),
            'rates' => $this->rates($stats['median_price']),
        ];
    }

    public function marketReport(array $scope, string $title, int $months = 12): array
    {
        $stats = $this->market->stats($scope, max($months, 24));

        return ['subject' => ['title' => $title, 'scope' => $scope, 'months' => $months], 'share' => $this->market->share($scope, $months), 'stats' => $stats];
    }

    /** Save a report snapshot with a share link (and an AI summary when Claude is connected). */
    public function save(string $type, string $title, array $snapshot, User $by, array $links = [], ?string $note = null): Report
    {
        if ($summary = $this->ai->summary($type, $snapshot)) {
            $snapshot['summary'] = $summary;
        }
        $snapshot['summary'] ??= $this->fallbackSummary($type, $snapshot);
        $snapshot['generated_at'] = now()->toIso8601String();

        return Report::create($links + ['type' => $type, 'title' => $title, 'snapshot' => $snapshot, 'agent_note' => $note, 'token' => Str::random(32),
            'user_id' => $by->id, 'staff_id' => $by->staff?->id]);
    }

    /** A plain summary built from the figures when no AI key is set. */
    public function fallbackSummary(string $type, array $s): string
    {
        $m = fn ($v) => $v ? 'R'.($v >= 1e6 ? number_format($v / 1e6, 2).'m' : number_format($v / 1e3, 0).'k') : null;
        $st = $s['stats'] ?? [];
        $parts = [];
        if (! empty($s['valuation']['estimate'])) {
            $v = $s['valuation'];
            $parts[] = 'We estimate this property at about '.$m($v['estimate']).' (likely range '.$m($v['low']).' – '.$m($v['high']).', '.mb_strtolower($v['confidence_label']).' confidence), based on '.count($v['comparables']).' comparable sales.';
        }
        if (! empty($st['sales'])) {
            $parts[] = $st['sales'].' sales were recorded'.(! empty($st['median_price']) ? ' at a median of '.$m($st['median_price']) : '').(isset($st['growth_percent']) ? ', with prices '.($st['growth_percent'] >= 0 ? 'up ' : 'down ').abs($st['growth_percent']).'% over the period' : '').'.';
        }
        if (! empty($st['median_days_on_market'])) {
            $parts[] = 'Homes typically sell in about '.(int) $st['median_days_on_market'].' days.';
        }
        if (! empty($s['safety']['change_percent'])) {
            $parts[] = 'Reported crime at '.$s['safety']['precinct'].' police station is '.($s['safety']['change_percent'] <= 0 ? 'down ' : 'up ').abs($s['safety']['change_percent']).'% on the previous year.';
        }

        return $parts ? implode(' ', $parts) : 'There is not much recorded sales data here yet — figures will fill in as sales, listings and municipal data are added.';
    }

    public function subject(Property $p): array
    {
        return ['lat' => $p->lat, 'lng' => $p->lng, 'suburb' => $p->suburb, 'scheme_id' => $p->scheme_id, 'property_type' => $p->property_type,
            'beds' => $p->beds, 'floor_m2' => $p->floor_m2, 'land_m2' => $p->land_m2];
    }

    public function describe(Property $p): array
    {
        return ['id' => $p->id, 'title' => $p->label(), 'kind' => $p->kind, 'erf' => $p->erf, 'portion' => $p->portion, 'township' => $p->township,
            'scheme' => $p->scheme?->name, 'unit' => $p->unit, 'suburb' => $p->suburb, 'town' => $p->town, 'municipality' => $p->municipality, 'province' => $p->province,
            'lat' => $p->lat, 'lng' => $p->lng, 'land_m2' => $p->land_m2, 'floor_m2' => $p->floor_m2, 'beds' => $p->beds, 'baths' => $p->baths,
            'property_type' => $p->property_type, 'municipal_value' => $p->municipal_value, 'municipal_roll_year' => $p->municipal_roll_year,
            'last_sale_date' => $p->last_sale_date?->toDateString(), 'last_sale_price' => $p->last_sale_price, 'owner_type' => $p->owner_type, 'sg_code' => $p->sg_code];
    }

    private function rates(?float $price): array
    {
        $prime = Rate::prime();

        return ['prime' => $prime, 'deposit_percent' => 10,
            'monthly_bond' => $price ? Market::bond($price * 0.9, $prime) : null,
            'income_needed' => $price ? round(Market::bond($price * 0.9, $prime) / 0.3, -2) : null,
            'transfer_duty' => $price ? Market::transferDuty($price) : null];
    }

    private function centre(array $scope, array $stats): array
    {
        if (isset($scope['lat'], $scope['lng'])) {
            return [(float) $scope['lat'], (float) $scope['lng']];
        }
        if (isset($scope['area_id']) && ($a = Area::find($scope['area_id'])) && $a->lat) {
            return [$a->lat, $a->lng];
        }
        $pts = collect($stats['heat'] ?? []);

        return $pts->count() ? [$pts->avg(fn ($h) => $h[1]), $pts->avg(fn ($h) => $h[0])] : [null, null];
    }
}
