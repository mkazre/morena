<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Insights\Area;
use App\Models\Insights\Connector;
use App\Models\Insights\MarketListing;
use App\Models\Insights\Property;
use App\Models\Insights\Report;
use App\Models\Insights\Scheme;
use App\Models\Insights\Transfer;
use App\Models\Insights\Watch;
use App\Services\Insights\Ai;
use App\Services\Insights\Afrigis;
use App\Services\Insights\DeedsLookup;
use App\Services\Insights\Geo;
use App\Services\Insights\Geocoder;
use App\Services\Insights\Market;
use App\Services\Insights\PropertyResolver;
use App\Services\Insights\Reports;
use App\Services\Insights\Watches;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Property Insights for staff: search, property / area / scheme / market reports, map layers, prospecting, watches. */
class InsightsController extends Controller
{
    public function __construct(private Market $market, private Reports $reports) {}

    /** GET /insights — the landing dashboard. */
    public function overview(Request $request)
    {
        $since = now()->subMonths(12);
        $sales = Transfer::where('sale_date', '>=', $since)->with('property')->orderByDesc('sale_date')->limit(12)->get();
        $topSuburbs = Property::query()->whereNotNull('suburb')->whereHas('transfers', fn ($t) => $t->where('sale_date', '>=', $since))
            ->selectRaw('suburb, count(*) as n')->groupBy('suburb')->orderByDesc('n')->limit(8)->pluck('n', 'suburb');

        return [
            'counts' => [
                'properties' => Property::count(), 'sales_12m' => Transfer::where('sale_date', '>=', $since)->count(),
                'active_listings' => MarketListing::where('listing_type', 'sale')->where('status', 'active')->count(),
                'valued' => Property::whereNotNull('municipal_value')->count(), 'schemes' => Scheme::count(), 'areas' => Area::count(),
                'reports' => Report::count(), 'my_reports' => Report::where('user_id', $request->user()->id)->count(),
            ],
            'prime' => \App\Models\Insights\Rate::prime(),
            'recent_sales' => $sales->map(fn ($s) => ['date' => $s->sale_date->toDateString(), 'price' => $s->price, 'property' => $s->property?->label(),
                'property_id' => $s->property_id, 'suburb' => $s->property?->suburb])->values(),
            'top_suburbs' => $topSuburbs->map(fn ($n, $s) => ['suburb' => $s, 'sales' => $n, 'median' => Geo::median(
                Transfer::where('sale_date', '>=', $since)->whereHas('property', fn ($p) => $p->where('suburb', $s))->pluck('price')->all())])->values(),
            'sources' => collect(config('insights.connectors'))->map(fn ($c, $key) => ['key' => $key, 'name' => $c['name'], 'tier' => $c['tier'],
                'on' => Connector::for($key)->ready()])->values(),
            'ai' => app(Ai::class)->ready(),
            'map_style' => config('insights.map_style'),
            'my_watches' => Watch::where('user_id', $request->user()->id)->get(['id', 'name', 'suburbs']),
        ];
    }

    /** GET /insights/search?q= — properties, schemes, suburbs, and address suggestions. */
    public function search(Request $request, Geocoder $geo)
    {
        $q = trim((string) $request->input('q'));
        if (mb_strlen($q) < 2) {
            return ['properties' => [], 'schemes' => [], 'suburbs' => [], 'addresses' => []];
        }
        $like = '%'.$q.'%';
        $props = Property::with('scheme')->where(fn ($w) => $w->where('address', 'like', $like)->orWhere('street', 'like', $like)
            ->orWhere('erf', $q)->orWhere('sg_code', $q)->orWhereHas('scheme', fn ($s) => $s->where('name', 'like', $like)))->limit(8)->get();
        $suburbs = Property::where('suburb', 'like', $like)->select('suburb')->distinct()->limit(6)->pluck('suburb')
            ->merge(Area::where('kind', 'suburb')->where('name', 'like', $like)->limit(6)->pluck('name'))->unique()->take(6)->values();

        return [
            'properties' => $props->map(fn ($p) => ['id' => $p->id, 'label' => $p->label(), 'suburb' => $p->suburb, 'type' => $p->property_type])->values(),
            'schemes' => Scheme::where('name', 'like', $like)->limit(6)->get(['id', 'name', 'suburb', 'kind']),
            'suburbs' => $suburbs,
            'addresses' => $request->boolean('addresses', true) && $props->count() < 3 ? $geo->suggest($q) : [],
        ];
    }

    /** POST /insights/locate — turn an address (or a map click) into a property, creating it if new. */
    public function locate(Request $request, Geocoder $geo, PropertyResolver $resolver)
    {
        $d = $request->validate([
            'address' => ['nullable', 'required_without:lat', 'string', 'max:255'],
            'lat' => ['nullable', 'numeric', 'between:-35.5,-21.5'], 'lng' => ['nullable', 'numeric', 'between:16,33.5'],
            'suburb' => ['nullable', 'string', 'max:120'], 'unit' => ['nullable', 'string', 'max:20'], 'scheme' => ['nullable', 'string', 'max:160'],
            'erf' => ['nullable', 'string', 'max:40'], 'property_type' => ['nullable', Rule::in(array_keys(\App\Models\Listing::PROPERTY_TYPES))],
            'seoid' => ['nullable', 'string', 'max:80'],
        ], ['lat.between' => 'That point is outside South Africa.', 'lng.between' => 'That point is outside South Africa.']);
        // An AfriGIS suggestion carries its own id: take its exact address. A map click gets its address from AfriGIS too.
        $hit = ! empty($d['seoid']) && \App\Services\Insights\Afrigis::ready()
            ? rescue(fn () => app(\App\Services\Insights\Afrigis::class)->details($d['seoid']), null, report: false)
            : null;
        $hit ??= isset($d['lat']) ? $geo->reverse((float) $d['lat'], (float) $d['lng']) : $geo->geocode($d['address']);
        abort_if(! isset($d['lat']) && ! $hit, 422, 'We couldn\'t find that address on the map. Try adding the suburb and town.');
        $address = $d['address'] ?? ($hit['label'] ?? null);
        if ($hit && $hit['road']) {
            $address = trim(($hit['house_number'] ? $hit['house_number'].' ' : '').$hit['road']);
        }
        $p = $resolver->resolve([
            'address' => $address, 'suburb' => $d['suburb'] ?? $hit['suburb'] ?? null, 'town' => $hit['town'] ?? null, 'province' => $hit['province'] ?? null,
            'postal_code' => $hit['postal_code'] ?? null, 'municipality' => $hit['municipality'] ?? null,
            'lat' => $d['lat'] ?? $hit['lat'], 'lng' => $d['lng'] ?? $hit['lng'], 'geo_source' => isset($d['lat']) ? 'manual' : ($hit['source'] ?? 'manual'),
            'unit' => $d['unit'] ?? null, 'scheme' => $d['scheme'] ?? null, 'erf' => $d['erf'] ?? null, 'property_type' => $d['property_type'] ?? null,
        ], 'lookup', (string) $request->user()->id);
        // Remember AfriGIS's id for a street address: deeds, diagrams and area trends start from it.
        if (($hit['source'] ?? null) === 'afrigis' && ! empty($hit['seoid']) && array_intersect(['street_address', 'street_address_level_1'], $hit['types'] ?? [])
            && empty($p->sources['afrigis_seoid']) && ! $p->scheme_id) {
            $p->forceFill(['sources' => ['afrigis_seoid' => $hit['seoid']] + ($p->sources ?? [])])->save();
        }

        return ['id' => $p->id, 'label' => $p->label()];
    }

    /** GET /insights/properties/{id} — everything about a property (live; save it as a report to share). */
    public function property(Request $request, Property $property)
    {
        $data = $this->reports->property($property, array_filter(['condition_adjust' => $request->has('condition') ? (float) $request->input('condition') : null], fn ($v) => $v !== null));
        $data['deeds_available'] = (bool) app(DeedsLookup::class)->provider();
        $data['ai'] = app(Ai::class)->ready();
        $loom = \App\Services\Insights\Loom::connector();
        $data['loom'] = ['on' => $loom->ready(), 'valuation' => $property->sources['loom_valuation'] ?? null, 'report' => $loom->ready() && filled($loom->cred('report_path'))];
        $data['crm_listings'] = \App\Models\Listing::where('insight_property_id', $property->id)->get(['id', 'title', 'price', 'status', 'listed_at']);
        $data['afrigis'] = $this->afrigisFor($property, $request->input('trend_class', 'all'));

        return $data + ['summary' => $this->reports->fallbackSummary('property', $data)];
    }

    /** What AfriGIS knows about a property: Deeds Office details (once pulled) and the suburb's yearly sales & bonds. */
    private function afrigisFor(Property $property, string $class = 'all'): array
    {
        if (! Afrigis::ready()) {
            return ['on' => false];
        }
        // Per suburb (shared by every property in it, so a page view rarely costs a call); the property's own id if no suburb.
        $seoid = ($property->sources['afrigis_seoid'] ?? null) ?: ($property->sources['afrigis_parcel_seoid'] ?? null);
        $trends = $property->suburb ? rescue(fn () => app(Afrigis::class)->suburbTrends($property->suburb, $property->town, $class), null, report: false)
            : ($seoid ? rescue(fn () => app(Afrigis::class)->trends($seoid, 'sublocality_level_1', $class), null, report: false) : null);

        return ['on' => true, 'deeds' => $property->sources['afrigis'] ?? null, 'trends' => $trends];
    }

    /** POST /insights/properties/{id}/afrigis — Deeds Office owners, title deed, SG code and the latest transfer from AfriGIS. */
    public function afrigis(Request $request, Property $property, Afrigis $afrigis)
    {
        return $afrigis->enrich($property, $request->user());
    }

    /** GET /insights/properties/{id}/diagrams — the Surveyor-General diagrams AfriGIS holds for this property. */
    public function diagrams(Property $property, Afrigis $afrigis)
    {
        abort_unless(Afrigis::ready(), 422, 'Switch AfriGIS on under Insights → Data Sources to see SG diagrams.');
        try {
            return $afrigis->diagrams($property);
        } catch (\Throwable $e) {
            abort(422, mb_substr($e->getMessage(), 0, 300));
        }
    }

    /** GET /insights/diagram?kind=image|thumbnail|zip&id= — one SG diagram (or all of them as a ZIP), passed through from AfriGIS. */
    public function diagram(Request $request, Afrigis $afrigis)
    {
        $d = $request->validate(['kind' => ['required', Rule::in(['image', 'thumbnail', 'zip'])], 'id' => ['required', 'string', 'max:2000']]);
        abort_unless(Afrigis::ready(), 422, 'AfriGIS isn’t switched on.');
        $file = $afrigis->download($d['kind'], $d['id']);
        $ext = $d['kind'] === 'zip' ? 'zip' : (str_contains($file['type'], 'jpeg') ? 'jpg' : (str_contains($file['type'], 'pdf') ? 'pdf' : 'png'));

        return response($file['body'], 200, ['Content-Type' => $file['type'], 'Cache-Control' => 'private, max-age=86400',
            'Content-Disposition' => ($d['kind'] === 'zip' ? 'attachment' : 'inline').'; filename="sg-diagram.'.$ext.'"']);
    }

    /** POST /insights/owner-search {id_number, reason} — properties registered to a South African ID number (AfriGIS). */
    public function ownerSearch(Request $request, Afrigis $afrigis)
    {
        $d = $request->validate([
            'id_number' => ['required', 'regex:/^\d{13}$/'],
            'reason' => ['required', 'string', 'min:5', 'max:200'],
        ], ['id_number.regex' => 'Enter a 13-digit South African ID number.', 'reason.required' => 'Say why you are searching (e.g. FICA for the seller of 12 Oak St). It is kept in the audit log.']);
        \App\Models\AuditLog::write('insights', 'Deeds search by ID number '.substr($d['id_number'], 0, 6).'******* — '.$d['reason']);

        return $afrigis->person($d['id_number'], $request->user());
    }

    /** PUT /insights/properties/{id} — agents correct or add details (size, bedrooms, position). */
    public function updateProperty(Request $request, Property $property)
    {
        $d = $request->validate([
            'beds' => ['nullable', 'integer', 'between:0,30'], 'baths' => ['nullable', 'numeric', 'between:0,30'],
            'floor_m2' => ['nullable', 'integer', 'between:5,100000'], 'land_m2' => ['nullable', 'integer', 'between:5,10000000'],
            'property_type' => ['nullable', Rule::in(array_keys(\App\Models\Listing::PROPERTY_TYPES))],
            'erf' => ['nullable', 'string', 'max:40'], 'unit' => ['nullable', 'string', 'max:20'], 'address' => ['nullable', 'string', 'max:255'],
            'suburb' => ['nullable', 'string', 'max:120'], 'lat' => ['nullable', 'numeric', 'between:-35.5,-21.5'], 'lng' => ['nullable', 'numeric', 'between:16,33.5'],
        ]);
        if (isset($d['suburb'])) {
            $d['suburb'] = Geo::suburb($d['suburb']);
        }
        if (isset($d['address'])) {
            [$d['street_number'], $d['street']] = PropertyResolver::splitStreet($d['address']);
        }
        if (isset($d['lat'])) {
            $d['geo_source'] = 'manual';
        }
        $property->update($d);

        return ['ok' => true, 'subject' => $this->reports->describe($property->fresh())];
    }

    /** POST /insights/properties/{id}/deeds — paid deeds lookup (when a provider is switched on). */
    public function deeds(Request $request, Property $property, DeedsLookup $deeds)
    {
        return $deeds->enrich($property, $request->user());
    }

    /** POST /insights/properties/{id}/loom — pull this property from LOOM (transfers, SG code, LOOM's valuation). */
    public function loom(Request $request, Property $property, \App\Services\Insights\Loom $loom)
    {
        return $loom->enrich($property, $request->user());
    }

    /** GET /insights/properties/{id}/loom-report — LOOM's own property report (opens the PDF or redirects to LOOM's link). */
    public function loomReport(Property $property, \App\Services\Insights\Loom $loom)
    {
        $r = $loom->report($property);

        return isset($r['pdf'])
            ? response($r['pdf'], 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="LOOM report - '.str_replace('"', '', $property->label()).'.pdf"'])
            : redirect()->away($r['url']);
    }

    /** POST /insights/properties/{id}/condition — AI condition & quality score from photos (uploaded, or the CRM listing's photo). */
    public function condition(Request $request, Property $property, Ai $ai)
    {
        abort_unless($ai->ready(), 422, 'Connect Claude AI under Insights → Data Sources to score photos.');
        $request->validate(['photos' => ['nullable', 'array', 'max:6'], 'photos.*' => ['image', 'max:8192']]);
        $images = collect($request->file('photos', []))->map(fn ($f) => (string) file_get_contents($f->getRealPath()))->all();
        if (! $images) {
            foreach (\App\Models\Listing::where('insight_property_id', $property->id)->whereNotNull('photo_path')->get() as $l) {
                $images[] = rescue(fn () => \Illuminate\Support\Facades\Storage::get($l->photo_path), null, report: false);
            }
            $images = array_values(array_filter($images));
        }
        abort_unless($images, 422, 'Add one or more photos of the property.');
        $score = $ai->condition($images);
        abort_unless($score, 422, 'The photos could not be scored — try clearer photos of the inside.');

        return $score;
    }

    /** GET /insights/area?suburb=|area_id=|lat&lng&km=|street&suburb= */
    public function area(Request $request)
    {
        $scope = $this->scope($request);

        $data = $this->reports->area($scope, $this->scopeTitle($scope));
        $loomArea = isset($scope['suburb']) ? app(\App\Services\Insights\Loom::class)->area($scope['suburb']) : null;
        $data['loom'] = $loomArea ? collect(\Illuminate\Support\Arr::dot((array) $loomArea))->filter(fn ($v) => is_numeric($v))->take(16)
            ->map(fn ($v, $k) => ['label' => ucfirst(mb_strtolower(trim(str_replace('_', ' ', preg_replace('/(?<!^)([A-Z])/', ' $1', (string) \Illuminate\Support\Str::afterLast((string) $k, '.')))))),
                'value' => (float) $v])->values()->all() : null;
        $data['afrigis'] = Afrigis::ready() && isset($scope['suburb'])
            ? ['on' => true, 'trends' => rescue(fn () => app(Afrigis::class)->suburbTrends($scope['suburb'], null, $request->input('trend_class', 'all')), null, report: false)]
            : ['on' => false];

        return $data + ['scope' => $scope, 'summary' => $this->reports->fallbackSummary('area', $data)];
    }

    public function scheme(Scheme $scheme)
    {
        $data = $this->reports->scheme($scheme);

        return $data + ['summary' => $this->reports->fallbackSummary('scheme', $data)];
    }

    /** GET /insights/market?suburb=&months= */
    public function market(Request $request)
    {
        $scope = $this->scope($request);

        return $this->reports->marketReport($scope, $this->scopeTitle($scope), (int) $request->input('months', 12));
    }

    /** POST /insights/valuation — quick valuation from details (no saved property needed). */
    public function valuation(Request $request)
    {
        $d = $request->validate([
            'suburb' => ['required_without:lat', 'nullable', 'string', 'max:120'], 'lat' => ['nullable', 'numeric'], 'lng' => ['nullable', 'numeric'],
            'property_type' => ['nullable', Rule::in(array_keys(\App\Models\Listing::PROPERTY_TYPES))], 'beds' => ['nullable', 'integer', 'between:0,30'],
            'floor_m2' => ['nullable', 'integer', 'between:5,100000'], 'condition' => ['nullable', 'numeric', 'between:-0.1,0.1'],
        ]);

        return $this->market->valuation(array_filter($d + ['condition_adjust' => $d['condition'] ?? null], fn ($v) => $v !== null));
    }

    /** GET /insights/map?bbox=minLng,minLat,maxLng,maxLat&layer=sales|listings|prospects|rentals&months= — points for the map. */
    public function map(Request $request)
    {
        $b = array_map('floatval', explode(',', (string) $request->input('bbox')));
        abort_unless(count($b) === 4, 422, 'bbox is required.');
        $layer = $request->input('layer', 'sales');
        $props = Property::whereBetween('lng', [$b[0], $b[2]])->whereBetween('lat', [$b[1], $b[3]]);
        $months = (int) $request->input('months', 24);

        $features = match ($layer) {
            'listings', 'rentals' => MarketListing::with('property:id,lat,lng,address,street,street_number,suburb,scheme_id,unit,erf,township')
                ->where('listing_type', $layer === 'rentals' ? 'rental' : 'sale')->where('status', 'active')
                ->whereIn('property_id', (clone $props)->select('id'))->limit(1500)->get()
                ->map(fn ($l) => [$l->property->lng, $l->property->lat, ['id' => $l->property_id, 'price' => $l->asking_price, 'label' => $l->property->label(), 'beds' => $l->beds,
                    'mine' => $l->agency_key === \App\Services\Insights\CrmSync::agencyKey()]]),
            'prospects' => (clone $props)->whereNotNull('last_sale_date')->where('last_sale_date', '<=', now()->subYears((int) $request->input('years', config('insights.likely_to_sell_years'))))
                ->limit(2000)->get()->map(fn ($p) => [$p->lng, $p->lat, ['id' => $p->id, 'label' => $p->label(), 'years' => $p->ownedYears(), 'price' => $p->last_sale_price, 'value' => $p->municipal_value]]),
            default => Transfer::with('property:id,lat,lng,address,street,street_number,suburb,scheme_id,unit,erf,township')->where('sale_date', '>=', now()->subMonths($months))
                ->whereIn('property_id', (clone $props)->select('id'))->limit(3000)->get()
                ->map(fn ($t) => [$t->property->lng, $t->property->lat, ['id' => $t->property_id, 'price' => $t->price, 'date' => $t->sale_date->toDateString(), 'label' => $t->property->label()]]),
        };

        return ['type' => 'FeatureCollection', 'features' => $features->values()->map(fn ($f) => ['type' => 'Feature',
            'geometry' => ['type' => 'Point', 'coordinates' => [(float) $f[0], (float) $f[1]]], 'properties' => $f[2]])->all()];
    }

    /** GET /insights/prospects?suburb=|watch=&years=&type= — owners most likely to sell, longest-held first. */
    public function prospects(Request $request, Watches $watches)
    {
        $years = (int) $request->input('years', config('insights.likely_to_sell_years'));
        $q = Property::whereNotNull('last_sale_date')->where('last_sale_date', '<=', now()->subYears($years));
        if ($request->filled('watch')) {
            $w = Watch::where('user_id', $request->user()->id)->findOrFail($request->integer('watch'));
            $q->whereIn('id', $watches->propertyIds($w));
        } elseif ($request->filled('lat') || $request->filled('street') || $request->filled('area_id')) {
            $scope = $this->scope($request);
            $q->whereIn('id', $this->market->properties($scope)->select('id'));
        } elseif ($request->filled('suburb')) {
            $q->where('suburb', Geo::suburb($request->string('suburb')));
        }
        $q->when($request->filled('type'), fn ($w) => $w->where('property_type', $request->string('type')));
        $rows = $q->orderBy('last_sale_date')->limit(300)->get();

        return ['years' => $years, 'count' => $rows->count(), 'data' => $rows->map(function ($p) {
            $growth = $p->last_sale_price ? ($p->municipal_value ? round(($p->municipal_value - $p->last_sale_price) / $p->last_sale_price * 100) : null) : null;
            // Likely-to-sell score: long ownership + big equity gain + older owners' typical moving age (from ownership band).
            $score = min(100, (int) round(min($p->ownedYears() ?? 0, 20) * 3.5 + max(0, min(($growth ?? 0) / 4, 30))));

            return ['id' => $p->id, 'label' => $p->label(), 'suburb' => $p->suburb, 'type' => $p->property_type, 'years' => $p->ownedYears(),
                'bought' => $p->last_sale_date?->toDateString(), 'paid' => $p->last_sale_price, 'municipal_value' => $p->municipal_value,
                'equity_growth_percent' => $growth, 'owner_type' => $p->owner_type, 'score' => $score, 'lat' => $p->lat, 'lng' => $p->lng];
        })->sortByDesc('score')->values()];
    }

    // ---- reports ------------------------------------------------------------------------------------------------

    public function reportsIndex(Request $request)
    {
        $all = $request->user()->hasAnyRole(['admin', 'branch_manager']) && $request->boolean('all');

        return ['data' => Report::query()->when(! $all, fn ($q) => $q->where('user_id', $request->user()->id))->latest()->limit(200)->get()
            ->map(fn ($r) => ['id' => $r->id, 'type' => $r->type, 'type_label' => Report::TYPES[$r->type] ?? $r->type, 'title' => $r->title, 'url' => $r->url(),
                'views' => $r->views, 'last_viewed_at' => $r->last_viewed_at?->toIso8601String(), 'created_at' => $r->created_at->toIso8601String()])];
    }

    /** POST /insights/reports {type, property_id|scheme_id|suburb|area_id|lat,lng,km, note, lead_id} */
    public function storeReport(Request $request)
    {
        app(\App\Platform\Entitlements::class)->ensure('insight_reports');
        $d = $request->validate([
            'type' => ['required', Rule::in(array_keys(Report::TYPES))],
            'property_id' => ['nullable', 'integer'], 'scheme_id' => ['nullable', 'integer'], 'note' => ['nullable', 'string', 'max:2000'],
            'lead_id' => ['nullable', 'integer', 'exists:leads,id'], 'condition' => ['nullable', 'numeric', 'between:-0.1,0.1'],
            'months' => ['nullable', 'integer', 'between:3,60'],
        ]);
        $user = $request->user();
        [$title, $snapshot, $links] = match ($d['type']) {
            'property', 'valuation' => (function () use ($d) {
                $p = Property::findOrFail($d['property_id'] ?? 0);

                return [($d['type'] === 'valuation' ? 'Valuation — ' : '').$p->label(), $this->reports->property($p, array_filter(['condition_adjust' => $d['condition'] ?? null])), ['property_id' => $p->id]];
            })(),
            'scheme' => (function () use ($d) {
                $s = Scheme::findOrFail($d['scheme_id'] ?? 0);

                return [$s->name, $this->reports->scheme($s), ['scheme_id' => $s->id]];
            })(),
            'area' => (function () use ($request) {
                $scope = $this->scope($request);

                return [$this->scopeTitle($scope), $this->reports->area($scope, $this->scopeTitle($scope)), ['area_id' => $scope['area_id'] ?? null, 'params' => $scope]];
            })(),
            'market' => (function () use ($request, $d) {
                $scope = $this->scope($request);

                return ['Market insights — '.$this->scopeTitle($scope), $this->reports->marketReport($scope, $this->scopeTitle($scope), $d['months'] ?? 12), ['params' => $scope]];
            })(),
        };
        $snapshot['agent'] = $this->agentBlock($user);
        $report = $this->reports->save($d['type'], $title, $snapshot, $user, $links + ['lead_id' => $d['lead_id'] ?? null], $d['note'] ?? null);

        return ['id' => $report->id, 'url' => $report->url(), 'title' => $report->title, 'summary' => $report->snapshot['summary'] ?? null];
    }

    public function destroyReport(Request $request, Report $report)
    {
        abort_unless($report->user_id === $request->user()->id || $request->user()->hasRole('admin'), 403);
        $report->delete();

        return response()->noContent();
    }

    // ---- farming-area watches -------------------------------------------------------------------------------------

    public function watches(Request $request, Watches $watches)
    {
        return ['data' => Watch::where('user_id', $request->user()->id)->get()->map(fn ($w) => [
            'id' => $w->id, 'name' => $w->name, 'suburbs' => $w->suburbs ?? [], 'geometry' => $w->geometry ? json_decode($w->geometry, true) : null,
            'email_weekly' => $w->email_weekly, 'changes' => $watches->changes($w, now()->subDays(30)),
        ])];
    }

    public function storeWatch(Request $request)
    {
        $d = $this->validatedWatch($request);

        return Watch::create($d + ['user_id' => $request->user()->id]);
    }

    public function updateWatch(Request $request, Watch $watch)
    {
        abort_unless($watch->user_id === $request->user()->id, 404);
        $watch->update($this->validatedWatch($request));

        return $watch;
    }

    public function destroyWatch(Request $request, Watch $watch)
    {
        abort_unless($watch->user_id === $request->user()->id, 404);
        $watch->delete();

        return response()->noContent();
    }

    private function validatedWatch(Request $request): array
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'suburbs' => ['nullable', 'array', 'max:30'], 'suburbs.*' => ['string', 'max:120'],
            'geometry' => ['nullable', 'array'], 'email_weekly' => ['sometimes', 'boolean'],
        ]);
        abort_if(empty($d['suburbs']) && empty($d['geometry']), 422, 'Choose at least one suburb or draw an area on the map.');
        if (isset($d['geometry'])) {
            abort_unless(in_array($d['geometry']['type'] ?? '', ['Polygon', 'MultiPolygon'], true), 422, 'Draw the area as a shape on the map.');
            $d['geometry'] = json_encode($d['geometry']);
        }
        $d['suburbs'] = array_values(array_filter(array_map([Geo::class, 'suburb'], $d['suburbs'] ?? [])));

        return $d;
    }

    // ---- helpers --------------------------------------------------------------------------------------------------

    private function scope(Request $request): array
    {
        $d = $request->validate([
            'suburb' => ['nullable', 'string', 'max:120'], 'area_id' => ['nullable', 'integer'], 'street' => ['nullable', 'string', 'max:160'],
            'lat' => ['nullable', 'numeric', 'between:-35.5,-21.5'], 'lng' => ['nullable', 'numeric', 'between:16,33.5'], 'km' => ['nullable', 'numeric', 'between:0.1,20'],
            'property_type' => ['nullable', Rule::in(array_keys(\App\Models\Listing::PROPERTY_TYPES))],
        ]);
        $scope = array_filter($d, fn ($v) => $v !== null && $v !== '');
        abort_if(! isset($scope['suburb']) && ! isset($scope['area_id']) && ! isset($scope['lat']) && ! isset($scope['street']), 422, 'Choose a suburb, street or point on the map.');

        return $scope;
    }

    private function scopeTitle(array $s): string
    {
        $type = isset($s['property_type']) ? ' — '.(\App\Models\Listing::PROPERTY_TYPES[$s['property_type']] ?? $s['property_type']) : '';

        return match (true) {
            isset($s['street']) => $s['street'].(isset($s['suburb']) ? ', '.Geo::suburb($s['suburb']) : '').$type,
            isset($s['area_id']) => (Area::find($s['area_id'])?->name ?? 'Area').$type,
            isset($s['suburb']) => Geo::suburb($s['suburb']).$type,
            default => 'Within '.($s['km'] ?? 1.5).'km of the selected point'.$type,
        };
    }

    /** The agent's details shown on shared reports (their business card details when they have one). */
    private function agentBlock($user): array
    {
        $staff = $user->staff;
        $card = $staff ? \App\Models\AgentCard::where('staff_id', $staff->id)->first() : null;
        $r = $card?->isLive() ? $card->resolved() : null;

        return ['name' => $user->name, 'title' => $r['job_title'] ?? $staff?->role_title, 'phone' => $r['phone'] ?? $user->phone, 'email' => $r['email'] ?? $user->email,
            'photo_url' => $card?->isLive() ? $card->photoUrl() : null, 'card_url' => $card?->isLive() ? $card->url() : null,
            'ppra' => $staff?->ffc_number, 'company' => \App\Models\Setting::current()->company_name];
    }
}
