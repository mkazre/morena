<?php

namespace App\Services\Insights;

use App\Models\Insights\Connector;
use App\Models\Insights\Lookup;
use App\Models\Insights\Property;
use App\Models\Insights\Transfer;
use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * AfriGIS (developers.afrigis.co.za): South African addresses, Deeds Office ownership, area sales & bond trends and
 * Surveyor-General diagrams.
 *
 * Sign-in is two-part, as AfriGIS documents it:
 *   1. POST https://auth.afrigis.services/oauth2/token (client credentials, Basic auth with the client ID + secret)
 *      → an access token valid for an hour (cached here for 55 minutes);
 *   2. every call sends "Authorization: Bearer <token>" and "x-api-key: <API key>" to https://afrigis.services/…
 *
 * Products used (each is a separate subscription on the AfriGIS account; a product that isn't on the key answers 403):
 *   Address search   places-autocomplete v3, geocode v4, places-details v4, reverse geocode v4
 *   Property search  property-search v3 — ownership by address / erf / scheme / farm / title deed / position, and by ID number
 *   Property analysis property-analysis v1 — yearly sales and bond figures for a suburb, town, municipality or province
 *   Property diagrams property-diagrams v1 — SG diagrams as images, thumbnails or a ZIP
 */
class Afrigis
{
    public const LEVELS = ['sublocality_level_1', 'sublocality_level_2', 'locality', 'adminarea_level_3', 'adminarea_level_2', 'adminarea_level_1', 'country'];

    public const CLASSES = ['all', 'full_titles', 'sectional_schemes'];

    public static function connector(): Connector
    {
        return Connector::for('afrigis');
    }

    public static function ready(): bool
    {
        return self::connector()->ready();
    }

    // ---- HTTP -----------------------------------------------------------------------------------------------

    public function http(?Connector $c = null): PendingRequest
    {
        $c ??= self::connector();

        return Http::baseUrl(rtrim((string) $c->cred('base_url'), '/'))->timeout(30)->acceptJson()
            ->withHeaders(['x-api-key' => (string) $c->cred('api_key'), 'User-Agent' => config('insights.user_agent')])
            ->withToken($this->token($c));
    }

    /** OAuth2 client-credentials token, cached until shortly before its hour runs out. */
    public function token(?Connector $c = null, bool $fresh = false): string
    {
        $c ??= self::connector();
        $key = 'afrigis-token:'.md5($c->cred('client_id').'|'.$c->cred('token_url'));
        if ($fresh) {
            Cache::forget($key);
        }
        if ($t = Cache::get($key)) {
            return $t;
        }
        $res = Http::asForm()->timeout(20)->withBasicAuth((string) $c->cred('client_id'), (string) $c->cred('client_secret'))
            ->post((string) $c->cred('token_url'), ['grant_type' => 'client_credentials']);
        if (! $res->successful() || ! $res->json('access_token')) {
            $why = $res->json('error_description') ?? $res->json('error') ?? ('HTTP '.$res->status());
            throw new \RuntimeException('AfriGIS sign-in failed: '.mb_substr((string) $why, 0, 200).'. Check the client ID and client secret.');
        }
        Cache::put($key, $res->json('access_token'), now()->addSeconds(max(60, (int) $res->json('expires_in', 3600) - 300)));

        return $res->json('access_token');
    }

    /** GET a path; answers the decoded body, or throws with AfriGIS's own message. A 404 / NO_RESULTS answers null. */
    private function get(string $path, array $query = []): ?array
    {
        $res = $this->http()->get($path, $query);
        if ($res->status() === 401) {
            $res = $this->http()->withToken($this->token(fresh: true))->get($path, $query); // token expired early
        }
        // Keys (trial ones especially) allow only a few calls a second: wait briefly and try again.
        // ("Limit Exceeded" is the plan's quota for the period, so retrying won't help.)
        for ($try = 1; $res->status() === 429 && $res->json('message') !== 'Limit Exceeded' && $try <= 3; $try++) {
            usleep(app()->runningUnitTests() ? 0 : 700000 * $try);
            $res = $this->http()->get($path, $query);
        }
        if ($res->status() === 404) {
            return null;
        }
        if (! $res->successful()) {
            throw new \RuntimeException($this->why($res));
        }

        return (array) $res->json();
    }

    private function why(Response $res): string
    {
        $msg = (string) ($res->json('message') ?? '');

        return match (true) {
            $res->status() === 403 => 'This AfriGIS product isn’t switched on for your API key ('.($msg ?: 'Forbidden').'). Ask AfriGIS to add it to your subscription.',
            $res->status() === 401 => 'AfriGIS refused the sign-in — check the API key.',
            $res->status() === 429 && $msg === 'Limit Exceeded' => 'Your AfriGIS plan’s usage limit for this product has been reached. It resets with your plan period, or ask AfriGIS for a bigger allowance.',
            $res->status() === 429 => 'AfriGIS’s request limit was reached — try again in a minute.',
            default => 'AfriGIS answered HTTP '.$res->status().($msg ? ': '.mb_substr($msg, 0, 200) : ''),
        };
    }

    private function log(string $query, string $status, ?int $propertyId = null, ?User $by = null): void
    {
        Lookup::create(['connector' => 'afrigis', 'query' => mb_substr($query, 0, 255), 'property_id' => $propertyId, 'user_id' => $by?->id ?? auth()->id(),
            'status' => $status, 'cost' => (float) config('insights.connectors.afrigis.cost', 0), 'created_at' => now()]);
    }

    // ---- connection test -------------------------------------------------------------------------------------

    /** Sign in, then try one address search: proves the client ID, secret and API key all work. */
    public function test(): array
    {
        $c = self::connector();
        if (! $c->ready()) {
            return ['ok' => false, 'message' => 'Fill in the client ID, client secret and API key, then switch AfriGIS on.'];
        }
        try {
            $this->token($c, fresh: true);
            $hit = $this->geocode('Church Square, Pretoria');

            return $hit
                ? ['ok' => true, 'message' => 'Signed in to AfriGIS — address search found '.$hit['label'].'.']
                : ['ok' => true, 'message' => 'Signed in to AfriGIS (the test address wasn’t found, but the keys work).'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => mb_substr($e->getMessage(), 0, 300)];
        }
    }

    // ---- addresses ---------------------------------------------------------------------------------------------

    /** Best match for an address, in the Geocoder's format (plus AfriGIS's seoid). Null when nothing matches. */
    public function geocode(string $q): ?array
    {
        $body = $this->get('/geocode/api/v4/address', ['query' => $q, 'max_results' => 1]);
        $hit = $body['result'][0] ?? null;
        if (! $hit) {
            return null;
        }
        $details = rescue(fn () => $this->details((string) $hit['seoid']), null, report: false);

        return $details ?? $this->place($hit);
    }

    /** Suggestions while typing. */
    public function suggest(string $q, int $limit = 6): array
    {
        $body = $this->get('/places-autocomplete/api/v3/autocomplete', ['query' => $q, 'max_results' => $limit]);

        return collect($body['result'] ?? [])->map(function ($r) {
            $parts = array_map('trim', explode(',', (string) ($r['description'] ?? '')));
            $street = in_array('street_address', $r['types'] ?? [], true) || in_array('street_address_level_1', $r['types'] ?? [], true);

            return ['label' => (string) ($r['description'] ?? $r['title'] ?? ''), 'seoid' => $r['seoid'] ?? $r['place_id'] ?? null,
                'suburb' => $street ? ($parts[1] ?? null) : null, 'town' => $street ? ($parts[2] ?? null) : ($parts[1] ?? null),
                'types' => $r['types'] ?? [], 'source' => 'afrigis'];
        })->filter(fn ($r) => $r['label'] !== '')->values()->all();
    }

    /** Full address parts for a seoid. */
    public function details(string $seoid): ?array
    {
        $r = $this->get('/places-details/api/v4/details', ['reference' => $seoid])['result'] ?? null;

        return $r ? $this->place($r) : null;
    }

    /** The address at a map position. */
    public function reverse(float $lat, float $lng): ?array
    {
        $r = $this->get('/srw-reversegeocode-sq/api/v4/storedquery/reversegeocode/smart', ['latitude' => $lat, 'longitude' => $lng, 'limit' => 1])['result'][0] ?? null;
        if (! $r) {
            return null;
        }

        return rescue(fn () => $this->details((string) $r['seoid']), null, report: false) ?? $this->place($r);
    }

    /** AfriGIS place → the Geocoder's array. */
    private function place(array $r): array
    {
        $part = fn (string $type) => collect($r['address_components'] ?? [])->first(fn ($c) => in_array($type, $c['types'] ?? [], true))['long_name'] ?? null;

        return [
            'lat' => (float) ($r['location']['lat'] ?? 0), 'lng' => (float) ($r['location']['lng'] ?? 0),
            'label' => (string) ($r['formatted_address'] ?? $r['description'] ?? ''),
            'house_number' => $part('street_number'), 'road' => $part('route'),
            'suburb' => $part('sublocality_level_1') ?? $part('sublocality'), 'town' => $part('locality'),
            'province' => $part('administrative_area_level_1'), 'postal_code' => $part('postal_code'),
            'municipality' => $part('administrative_area_level_3'),
            'seoid' => $r['seoid'] ?? $r['place_id'] ?? null, 'types' => $r['types'] ?? [], 'source' => 'afrigis',
        ];
    }

    // ---- Deeds Office ownership -----------------------------------------------------------------------------

    /**
     * Find the property at the Deeds Office (strongest identifier first: scheme + unit → erf → seoid → map position →
     * address), then merge the SG code, erf, extent, deeds office, owners and the latest transfer into the record.
     */
    public function enrich(Property $p, ?User $by = null): array
    {
        if (! self::ready()) {
            return ['ok' => false, 'message' => 'AfriGIS isn’t switched on yet. Add its keys under Insights → Data Sources.'];
        }
        try {
            [$query, $found] = $this->ownership($p);
            if (! $found) {
                $this->log('not found: '.$query, 'not_found', $p->id, $by);

                return ['ok' => false, 'message' => 'The Deeds Office has no match for this property at AfriGIS. Add the erf number (or scheme and unit) under Edit details and try again.'];
            }
            $added = $this->merge($p, $found);
            $this->log($query, 'ok', $p->id, $by);
            self::connector()->mark('ok', 'Last lookup '.now()->format('j M H:i'));
            $t = $found['latest_transfer_details'] ?? [];

            return ['ok' => true, 'added' => $added, 'message' => trim(($added ? $added.' transfer added from the Deeds Office. ' : 'Deeds details updated. ')
                .(! empty($t['purchased_price']) ? 'Last bought for R '.number_format((float) $t['purchased_price'], 0, '.', ' ').(! empty($t['purchased_date']) ? ' on '.date('j M Y', strtotime($t['purchased_date'])) : '').'.' : ''))];
        } catch (\Throwable $e) {
            $this->log('error: '.$p->label(), 'error', $p->id, $by);
            self::connector()->mark('error', $e->getMessage());

            return ['ok' => false, 'message' => mb_substr($e->getMessage(), 0, 300)];
        }
    }

    /** @return array{0: string, 1: ?array} the query used, and the best matching Deeds Office record */
    public function ownership(Property $p): array
    {
        $tries = [];
        $p->loadMissing('scheme');
        if ($p->scheme && $p->unit) {
            $tries[] = ['/property-search/v3/ownership/scheme', array_filter(['name' => $p->scheme->name, 'number' => $p->scheme->scheme_number, 'unit' => $p->unit])];
        }
        if ($p->erf) {
            $tries[] = ['/property-search/v3/ownership/erf', array_filter(['erf' => $p->erf, 'portion' => $p->portion, 'township' => $p->township ?: $p->suburb])];
        }
        if ($seoid = $this->seoid($p)) {
            $tries[] = ['/property-search/v3/ownership/address', ['reference' => $seoid]];
        }
        if ($p->lat !== null && $p->lng !== null) {
            $tries[] = ['/property-search/v3/ownership/location', ['latitude' => (float) $p->lat, 'longitude' => (float) $p->lng]];
        }
        $last = $p->label();
        foreach ($tries as [$path, $query]) {
            $last = basename($path).' '.http_build_query($query);
            $list = $this->get($path, $query)['result']['properties'] ?? [];
            if ($match = $this->bestMatch($list, $p)) {
                return [$last, $match];
            }
        }

        return [$last, null];
    }

    /** The property's AfriGIS address id, looked up once from its address and remembered. */
    public function seoid(Property $p): ?string
    {
        $sources = $p->sources ?? [];
        if (! empty($sources['afrigis_seoid'])) {
            return $sources['afrigis_seoid'];
        }
        $address = $p->address ?: trim($p->street_number.' '.$p->street);
        if (! $address || $p->scheme_id) {
            return null;
        }
        $hit = rescue(fn () => $this->geocode(implode(', ', array_filter([$address, $p->suburb, $p->town]))), null, report: false);
        // Only a street-level match identifies the property (a suburb-level hit would give the wrong erf).
        if (! $hit || ! array_intersect(['street_address', 'street_address_level_1', 'premise'], $hit['types'] ?? []) || ! $hit['seoid']) {
            return null;
        }
        $sources['afrigis_seoid'] = $hit['seoid'];
        $p->forceFill(['sources' => $sources])->save();

        return $hit['seoid'];
    }

    private function bestMatch(array $list, Property $p): ?array
    {
        $list = array_values(array_filter($list, 'is_array'));
        foreach ($list as $r) {
            $unitOk = ! $p->unit || (string) ($r['scheme']['unit'] ?? '') === ltrim((string) $p->unit, '0');
            $erfOk = ! $p->erf || (string) ($r['erf'] ?? '') === ltrim((string) $p->erf, '0');
            if (($p->sg_code && ($r['lpicode'] ?? null) === $p->sg_code) || ($unitOk && $erfOk && ($p->unit || $p->erf))) {
                return $r;
            }
        }

        return $list[0] ?? null;
    }

    /** Merge one Deeds Office record into the property. Returns the number of transfers added. */
    public function merge(Property $p, array $r): int
    {
        $scheme = $r['scheme'] ?? null;
        $fill = [
            'sg_code' => $r['lpicode'] ?? null, 'erf' => isset($r['erf']) ? (string) $r['erf'] : null,
            'portion' => ! empty($r['portion']) ? (string) $r['portion'] : null, 'township' => isset($r['township']) ? mb_convert_case(mb_strtolower($r['township']), MB_CASE_TITLE) : null,
            'unit' => $scheme['unit'] ?? null,
        ];
        foreach ($fill as $k => $v) {
            if ($v !== null && $v !== '' && ($p->{$k} === null || $p->{$k} === '')) {
                $p->{$k} = (string) $v;
            }
        }
        if (! empty($r['extent']) && ! $scheme && ! $p->land_m2) {
            $p->land_m2 = (int) round((float) $r['extent']);
        }
        if (! empty($r['extent']) && $scheme && ! $p->floor_m2) {
            $p->floor_m2 = (int) round((float) $r['extent']); // a section's extent is its floor area
        }
        if ($scheme && ! $p->scheme_id && ! empty($scheme['name'])) {
            $p->scheme_id = \App\Models\Insights\Scheme::firstOrCreate(['name' => mb_convert_case(mb_strtolower($scheme['name']), MB_CASE_TITLE)],
                ['kind' => 'sectional', 'scheme_number' => $scheme['number'] ?? null, 'suburb' => $p->suburb, 'town' => $p->town, 'lat' => $p->lat, 'lng' => $p->lng])->id;
            $p->kind = 'sectional';
        }

        $t = $r['latest_transfer_details'] ?? [];
        $buyers = collect($t['buyers'] ?? []);
        $ownerType = $this->ownerType($buyers->pluck('type')->filter()->first() ?? $buyers->pluck('name')->filter()->first());
        if ($ownerType) {
            $p->owner_type = $ownerType;
        }
        // Owner names are used on the property page only (never copied into shared reports); ID numbers aren't kept.
        $sources = $p->sources ?? [];
        $sources['afrigis'] = array_filter([
            'deeds_office' => $r['deeds_office'] ?? null, 'registration_division' => $r['registration_div'] ?? null, 'type' => $r['type'] ?? null,
            'title_deed' => $t['title_deed'] ?? null, 'extent' => $r['extent'] ?? null,
            'scheme' => $scheme ? array_filter(['name' => $scheme['name'] ?? null, 'number' => $scheme['number'] ?? null, 'year' => $scheme['year'] ?? null, 'unit' => $scheme['unit'] ?? null]) : null,
            'owners' => $buyers->map(fn ($b) => array_filter(['name' => $b['name'] ?? null, 'type' => $this->ownerType($b['type'] ?? $b['name'] ?? null),
                'share' => $b['share_perc'] ?? null, 'marital_status' => $b['marital_status'] ?? null]))->values()->all(),
            'at' => now()->toDateString(),
        ], fn ($v) => $v !== null && $v !== []);
        if (! empty($r['address']['seoid']) && empty($sources['afrigis_seoid'])) {
            $sources['afrigis_parcel_seoid'] = $r['address']['seoid'];
        }
        $p->sources = $sources;
        $p->save();

        $added = 0;
        $price = (float) ($t['purchased_price'] ?? 0);
        $date = $t['registration_date'] ?? $t['purchased_date'] ?? null;
        if ($price > 1 && $date && strtotime($date)) {
            $ref = $t['title_deed'] ?? ($r['lpicode'] ?? $p->id).':'.$date;
            $transfer = Transfer::firstOrCreate(['source' => 'afrigis', 'source_ref' => mb_substr((string) $ref, 0, 80)], [
                'property_id' => $p->id, 'sale_date' => date('Y-m-d', strtotime($t['purchased_date'] ?? $date)),
                'registration_date' => isset($t['registration_date']) ? date('Y-m-d', strtotime($t['registration_date'])) : null,
                'price' => $price, 'buyer_type' => $ownerType, 'confidence' => 98,
            ]);
            if ($transfer->wasRecentlyCreated) {
                $added++;
                app(CrmSync::class)->refreshLastSale($p);
            }
        }

        return $added;
    }

    /** Properties registered to an RSA ID number (FICA / ownership checks). Not stored; logged without the full ID. */
    public function person(string $idNumber, ?User $by = null): array
    {
        abort_unless(self::ready(), 422, 'AfriGIS isn’t switched on yet. Add its keys under Insights → Data Sources.');
        $masked = substr($idNumber, 0, 6).'*******';
        try {
            $r = $this->get('/property-search/v3/person', ['reference' => $idNumber])['result'] ?? null;
        } catch (\Throwable $e) {
            $this->log('person '.$masked, 'error', null, $by);
            abort(422, mb_substr($e->getMessage(), 0, 300));
        }
        $this->log('person '.$masked, $r ? 'ok' : 'not_found', null, $by);
        if (! $r) {
            return ['found' => false, 'properties' => []];
        }

        return ['found' => true, 'name' => $r['name'] ?? null, 'type' => $this->ownerType($r['type'] ?? null), 'marital_status' => $r['marital_status'] ?? null,
            'properties' => collect($r['property'] ?? [])->map(fn ($x) => [
                'type' => $x['type'] ?? null, 'township' => $x['township'] ?? null, 'erf' => $x['erf'] ?? null, 'portion' => $x['portion'] ?? null,
                'scheme' => $x['scheme'] ?? null, 'extent' => $x['extent'] ?? null, 'sg_code' => $x['lpicode'] ?? null,
                'address' => $x['address']['formatted_address'] ?? null,
                'title_deed' => $x['transfer']['title_deed'] ?? null, 'purchased_date' => $x['transfer']['purchased_date'] ?? null,
                'registration_date' => $x['transfer']['registration_date'] ?? null, 'price' => $x['transfer']['purchased_price'] ?? null,
                'share' => $x['transfer']['share_perc'] ?? null,
            ])->values()->all()];
    }

    private function ownerType(?string $v): ?string
    {
        $v = mb_strtolower(trim((string) $v));

        return match (true) {
            $v === '' => null,
            str_contains($v, 'trust') => 'trust',
            str_contains($v, 'company') || str_contains($v, 'pty') || str_contains($v, ' cc') || str_contains($v, 'close corp') || str_contains($v, 'juristic') || str_contains($v, 'ltd') => 'company',
            str_contains($v, 'state') || str_contains($v, 'municipal') || str_contains($v, 'republic') => 'state',
            default => 'natural',
        };
    }

    // ---- area sales & bond trends ------------------------------------------------------------------------------

    /**
     * Deeds Office sales and bond figures per year (1990 →) for the area around an address, at the chosen level.
     * Cached for a week — AfriGIS updates these monthly.
     */
    public function trends(string $seoid, string $level = 'sublocality_level_1', string $class = 'all'): ?array
    {
        $level = in_array($level, self::LEVELS, true) ? $level : 'sublocality_level_1';
        $class = in_array($class, self::CLASSES, true) ? $class : 'all';

        $key = 'afrigis-trends:'.md5($seoid.'|'.$level.'|'.$class);
        if (Cache::has($key)) {
            return Cache::get($key);
        }
        if (Cache::has($key.':failed')) {
            return null; // asked recently and refused (e.g. quota spent): don't spend a call on every page view
        }
        $query = ['reference' => $seoid, 'property_level' => $level, 'property_class' => $class];
        try {
            $sales = $this->get('/property-analysis/v1/sales/annual/address', $query)['result'] ?? null;
        } catch (\Throwable $e) {
            Cache::put($key.':failed', true, now()->addMinutes(30));
            $this->log('trends '.$level.' '.$class.' '.$seoid, 'error');
            self::connector()->mark('error', $e->getMessage());

            throw $e;
        }
        $bondsFailed = false;
        $bonds = rescue(fn () => $this->get('/property-analysis/v1/bonds/annual/address', $query)['result'] ?? null, function () use (&$bondsFailed) {
            $bondsFailed = true;

            return null;
        }, report: false);
        $this->log('trends '.$level.' '.$class.' '.$seoid, $sales ? 'ok' : 'not_found');
        $result = $sales ? $this->shapeTrends($sales, $bonds, $level, $class) : null;
        // A week when complete (AfriGIS updates monthly); only ten minutes when the bond figures didn't come through.
        Cache::put($key, $result, $bondsFailed ? now()->addMinutes(10) : now()->addDays(7));

        return $result;
    }

    private function shapeTrends(array $sales, ?array $bonds, string $level, string $class): array
    {
        $bondYears = collect($bonds['bonds_trend'] ?? [])->keyBy('registration_year');

        return [
            'area' => $sales['property_details']['address']['formatted_address'] ?? null,
            'level' => $level, 'class' => $class, 'updated' => $sales['updated_at'] ?? null,
            'years' => collect($sales['sales_trend'] ?? [])->map(function ($y) use ($bondYears) {
                $b = $bondYears[$y['registration_year']] ?? [];

                return [
                    'year' => (int) $y['registration_year'], 'sales' => (int) ($y['total_properties_sold'] ?? 0),
                    'median' => $y['median'] ?? null, 'median_growth_percent' => $y['median_growth_percent'] ?? null,
                    'p25' => $y['percentile_25'] ?? null, 'p75' => $y['percentile_75'] ?? null, 'average' => $y['avg'] ?? null,
                    'lowest' => $y['lowest_sale'] ?? null, 'highest' => $y['highest_sale'] ?? null, 'value' => $y['total_sales'] ?? null,
                    'bonds' => isset($b['total_registered_bonds']) ? (int) $b['total_registered_bonds'] : null,
                    'bond_median' => $b['median'] ?? null, 'bond_value' => $b['total_bond'] ?? null,
                ];
            })->sortBy('year')->values()->all(),
        ];
    }

    /** Trends for a suburb by name (found through address search). */
    public function suburbTrends(string $suburb, ?string $town = null, string $class = 'all'): ?array
    {
        $key = 'afrigis-suburb:'.md5(mb_strtolower($suburb.'|'.$town));
        $seoid = Cache::remember($key, now()->addDays(30), function () use ($suburb, $town) {
            $body = $this->get('/geocode/api/v4/address', ['query' => trim($suburb.($town ? ', '.$town : '')), 'max_results' => 3]);

            $results = collect($body['result'] ?? []);
            // Prefer the suburb itself; any address inside it works too (the figures are gathered at suburb level).
            $hit = $results->first(fn ($r) => array_intersect(['sublocality_level_1', 'sublocality', 'locality'], $r['types'] ?? [])) ?? $results->first();

            return $hit['seoid'] ?? '';
        });

        return $seoid ? $this->trends($seoid, 'sublocality_level_1', $class) : null;
    }

    // ---- SG diagrams ------------------------------------------------------------------------------------------

    /** SG diagrams for the property (by its address id, else its map position). */
    public function diagrams(Property $p): array
    {
        $seoid = ($p->sources['afrigis_seoid'] ?? null) ?: ($p->sources['afrigis_parcel_seoid'] ?? null) ?: $this->seoid($p);
        $body = $seoid
            ? $this->get('/property-diagrams/v1/data/by-seoid', ['seoid' => $seoid])
            : ($p->lat !== null ? $this->get('/property-diagrams/v1/data/by-coordinate', ['latitude' => (float) $p->lat, 'longitude' => (float) $p->lng]) : null);
        $this->log('diagrams '.$p->label(), $body ? 'ok' : 'not_found', $p->id);
        $r = $body['result'] ?? [];

        return ['documents' => collect($r['documents'] ?? [])->map(fn ($d) => ['id' => $d['id'] ?? null, 'number' => $d['documentNumber'] ?? null, 'page' => $d['pageNumber'] ?? null])
            ->filter(fn ($d) => $d['id'])->values()->all(), 'zip' => $r['zipFileDownloadId'] ?? null];
    }

    /** Download one diagram (image / thumbnail by document id) or all of them as a ZIP. */
    public function download(string $kind, string $id): array
    {
        [$path, $param] = match ($kind) {
            'zip' => ['/property-diagrams/v1/data/download-zip', 'zipFileDownloadId'],
            'thumbnail' => ['/property-diagrams/v1/data/download-thumbnail', 'documentId'],
            default => ['/property-diagrams/v1/data/download-image', 'documentId'],
        };
        $res = $this->http()->withHeaders(['Accept' => '*/*'])->get($path, [$param => rawurldecode($id)]);
        abort_unless($res->successful(), 422, $this->why($res));

        return ['body' => $res->body(), 'type' => $res->header('Content-Type') ?: ($kind === 'zip' ? 'application/zip' : 'image/png')];
    }

    // ---- admin explorer -----------------------------------------------------------------------------------------

    /** GET any AfriGIS path and see the raw answer (Data Sources → AfriGIS → API explorer). */
    public function explore(string $path): array
    {
        abort_unless(self::ready(), 422, 'Switch AfriGIS on with its keys first.');
        $res = $this->http()->get('/'.ltrim($path, '/'));
        $body = $res->json() ?? mb_substr($res->body(), 0, 4000);
        $this->log('explore '.$path, $res->successful() ? 'ok' : 'error');

        return ['status' => $res->status(), 'content_type' => $res->header('Content-Type'), 'body' => $body,
            'fields' => is_array($body) ? array_slice(array_keys(Arr::dot($body)), 0, 200) : []];
    }
}
