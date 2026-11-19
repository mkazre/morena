<?php

namespace App\Services\Insights;

use App\Models\Insights\Area;
use App\Models\Insights\Property;
use App\Models\Insights\Scheme;

/**
 * Finds the one property row that several sources describe (a CRM listing, a valuation-roll line, a deeds record)
 * and merges their details, so every report sees one property with its full history.
 *
 * Matching, strongest first: SG code → erf (+portion) in the township/suburb → scheme + unit → normalised street address.
 */
class PropertyResolver
{
    /** Normalised "12 oak street garsfontein" for address matching. */
    public static function addressKey(?string $address, ?string $suburb = null): ?string
    {
        $a = mb_strtolower(trim((string) $address));
        if ($a === '') {
            return null;
        }
        $a = preg_replace(['/\b(street|str)\b\.?/', '/\b(road|rd)\b\.?/', '/\b(avenue|ave|av)\b\.?/', '/\b(drive|dr)\b\.?/', '/\b(crescent|cres)\b\.?/', '/\b(close|cl)\b\.?/',
            '/\b(lane|ln)\b\.?/', '/\b(place|pl)\b\.?/', '/[^a-z0-9 ]/', '/\s+/'], ['st', 'rd', 'ave', 'dr', 'cres', 'cl', 'ln', 'pl', ' ', ' '], $a);
        $s = mb_strtolower(trim((string) $suburb));
        if ($s !== '' && ! str_contains($a, $s)) {
            $a .= ' '.$s;
        }

        return trim($a);
    }

    /** Split "12 Oak Street" into ["12", "Oak Street"]. */
    public static function splitStreet(?string $address): array
    {
        $first = trim(explode(',', (string) $address)[0]);
        if (preg_match('/^(\d+[a-zA-Z]?)\s+(.+)$/', $first, $m)) {
            return [$m[1], $m[2]];
        }

        return [null, $first ?: null];
    }

    /**
     * @param  array  $a  any of: sg_code, erf, portion, township, scheme, scheme_number, unit, address, suburb, town, municipality, province,
     *                    lat, lng, land_m2, floor_m2, beds, baths, property_type, kind
     * @param  string  $source  e.g. crm, roll, afrigis
     */
    public function resolve(array $a, string $source, ?string $sourceRef = null): Property
    {
        $a = array_filter($a, fn ($v) => $v !== null && $v !== '');
        $a['suburb'] = Geo::suburb($a['suburb'] ?? null);
        $scheme = isset($a['scheme']) ? $this->scheme($a) : null;

        $p = $this->find($a, $scheme);
        $p ??= new Property;

        // Fill gaps only — the first good value wins, except where the newer source is more precise.
        [$num, $street] = self::splitStreet($a['address'] ?? null);
        $fill = [
            'kind' => $a['kind'] ?? ($scheme ? 'sectional' : ((($a['property_type'] ?? null) === 'vacant_land') ? 'vacant' : 'freehold')),
            'sg_code' => $a['sg_code'] ?? null, 'erf' => $a['erf'] ?? null, 'portion' => $a['portion'] ?? null, 'township' => $a['township'] ?? null,
            'scheme_id' => $scheme?->id, 'unit' => $a['unit'] ?? null,
            'address' => $a['address'] ?? null, 'street_number' => $num, 'street' => $street,
            'suburb' => $a['suburb'] ?? null, 'town' => $a['town'] ?? null, 'municipality' => $a['municipality'] ?? null, 'province' => $a['province'] ?? null,
            'land_m2' => $a['land_m2'] ?? null, 'floor_m2' => $a['floor_m2'] ?? null, 'beds' => $a['beds'] ?? null, 'baths' => $a['baths'] ?? null,
            'property_type' => $a['property_type'] ?? null,
        ];
        foreach ($fill as $k => $v) {
            if ($v !== null && ($p->{$k} === null || $p->{$k} === '')) {
                $p->{$k} = $v;
            }
        }
        if (isset($a['lat'], $a['lng']) && ($p->lat === null || $source !== 'crm')) {
            $p->lat = $a['lat'];
            $p->lng = $a['lng'];
            $p->geo_source = $a['geo_source'] ?? $source;
        }
        if ($p->lat !== null && ! $p->area_id) {
            $p->area_id = $this->areaFor((float) $p->lat, (float) $p->lng, $p->suburb)?->id;
        }
        if (! $p->area_id && $p->suburb) {
            $p->area_id = Area::where('kind', 'suburb')->where('name', $p->suburb)->value('id');
        }
        $sources = $p->sources ?? [];
        if ($sourceRef !== null) {
            $sources[$source] = array_values(array_unique(array_merge((array) ($sources[$source] ?? []), [$sourceRef])));
        }
        $p->sources = $sources;
        $p->save();

        return $p;
    }

    private function find(array $a, ?Scheme $scheme): ?Property
    {
        if (! empty($a['sg_code'])) {
            if ($p = Property::where('sg_code', $a['sg_code'])->first()) {
                return $p;
            }
        }
        if ($scheme && ! empty($a['unit'])) {
            if ($p = Property::where('scheme_id', $scheme->id)->where('unit', $a['unit'])->first()) {
                return $p;
            }
        }
        if (! empty($a['erf'])) {
            $q = Property::where('erf', $a['erf'])->where('portion', $a['portion'] ?? null);
            $place = $a['township'] ?? $a['suburb'] ?? null;
            if ($place) {
                $q->where(fn ($w) => $w->where('township', $place)->orWhere('suburb', $place));
            }
            if ($p = $q->first()) {
                return $p;
            }
        }
        $key = self::addressKey($a['address'] ?? null, $a['suburb'] ?? null);
        if ($key && ! $scheme) {
            [$num, $street] = self::splitStreet($a['address'] ?? null);
            $candidates = Property::query()->whereNull('scheme_id')
                ->when($a['suburb'] ?? null, fn ($q, $s) => $q->where('suburb', $s))
                ->when($num, fn ($q) => $q->where('street_number', $num))
                ->limit(50)->get();
            foreach ($candidates as $c) {
                if (self::addressKey($c->address ?: trim($c->street_number.' '.$c->street), $c->suburb) === $key) {
                    return $c;
                }
            }
        }

        return null;
    }

    private function scheme(array $a): Scheme
    {
        $name = trim($a['scheme']);
        $s = Scheme::where('name', $name)->when($a['suburb'] ?? null, fn ($q, $sub) => $q->where(fn ($w) => $w->whereNull('suburb')->orWhere('suburb', $sub)))->first();

        return $s ?? Scheme::create(['name' => $name, 'kind' => ($a['kind'] ?? null) === 'estate' ? 'estate' : 'sectional',
            'scheme_number' => $a['scheme_number'] ?? null, 'suburb' => $a['suburb'] ?? null, 'town' => $a['town'] ?? null,
            'lat' => $a['lat'] ?? null, 'lng' => $a['lng'] ?? null]);
    }

    /** The suburb (or other) area whose outline contains the point; falls back to a same-named suburb. */
    public function areaFor(float $lat, float $lng, ?string $suburb = null): ?Area
    {
        $candidates = Area::where('kind', 'suburb')->whereNotNull('geometry')
            ->where(fn ($q) => $q->whereNull('bbox')->orWhere(fn ($w) => $w->where('lat', '>', $lat - 0.5)->where('lat', '<', $lat + 0.5)))
            ->get(['id', 'name', 'bbox', 'geometry']);
        foreach ($candidates as $area) {
            $b = $area->bbox;
            if ($b && ($lng < $b[0] || $lat < $b[1] || $lng > $b[2] || $lat > $b[3])) {
                continue;
            }
            if (Geo::inside($lat, $lng, json_decode((string) $area->geometry, true))) {
                return $area;
            }
        }

        return $suburb ? Area::where('kind', 'suburb')->where('name', Geo::suburb($suburb))->first() : null;
    }
}
