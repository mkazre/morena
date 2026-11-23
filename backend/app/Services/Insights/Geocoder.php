<?php

namespace App\Services\Insights;

use App\Models\Insights\Connector;
use App\Models\Insights\GeoCache;
use Illuminate\Support\Facades\Http;

/**
 * Address ↔ map position. Uses AfriGIS or Google when their keys are set (most precise — AfriGIS is South African
 * address data), otherwise OpenStreetMap (Nominatim, free; results cached for 90 days and requests kept polite as its
 * usage policy asks). If a paid service fails, the free one answers instead.
 */
class Geocoder
{
    /** @return array{lat: float, lng: float, label: string, suburb: ?string, town: ?string, province: ?string, postal_code: ?string, source: string}|null */
    public function geocode(string $address): ?array
    {
        $q = trim(preg_replace('/\s+/', ' ', $address));
        if ($q === '') {
            return null;
        }
        $key = 'geo:'.md5(mb_strtolower($q));
        $hit = GeoCache::where('key', $key)->where('fetched_at', '>', now()->subDays(90))->first();
        if ($hit) {
            return $hit->result ?: null;
        }

        $google = Connector::for('google');
        $result = match (true) {
            Afrigis::ready() => $this->afrigis($q),
            $google->ready() => $this->google($q, $google->cred('api_key')),
            default => $this->osm($q),
        };
        if ($result === false) {
            return null; // the service didn't answer — try again next time rather than remembering a failure
        }
        GeoCache::updateOrCreate(['key' => $key], ['kind' => 'geocode', 'result' => $result, 'fetched_at' => now()]);

        return $result;
    }

    /** Address suggestions while typing (AfriGIS when switched on, else OpenStreetMap; South Africa only). */
    public function suggest(string $q, int $limit = 6): array
    {
        if (mb_strlen(trim($q)) < 4) {
            return [];
        }
        if (Afrigis::ready()) {
            $key = 'sug-ag:'.md5(mb_strtolower(trim($q)));
            if ($hit = GeoCache::where('key', $key)->where('fetched_at', '>', now()->subDays(30))->first()) {
                return $hit->result ?? [];
            }
            $rows = rescue(fn () => app(Afrigis::class)->suggest($q, $limit), null, report: false);
            if ($rows !== null) {
                GeoCache::updateOrCreate(['key' => $key], ['kind' => 'geocode', 'result' => $rows, 'fetched_at' => now()]);

                return $rows;
            }
        }
        if (! Connector::for('osm')->enabled) {
            return [];
        }
        $key = 'sug:'.md5(mb_strtolower(trim($q)));
        if ($hit = GeoCache::where('key', $key)->where('fetched_at', '>', now()->subDays(30))->first()) {
            return $hit->result ?? [];
        }
        $rows = rescue(fn () => Http::withHeaders(['User-Agent' => config('insights.user_agent')])->timeout(8)
            ->get('https://nominatim.openstreetmap.org/search', ['q' => $q, 'format' => 'jsonv2', 'countrycodes' => 'za', 'addressdetails' => 1, 'limit' => $limit])
            ->throw()->json(), false, report: false);
        if ($rows === false) {
            Connector::for('osm')->mark('error', 'OpenStreetMap did not answer — check the server can reach nominatim.openstreetmap.org.');

            return [];
        }
        $out = collect($rows)->map(fn ($r) => $this->fromOsm($r))->filter()->values()->all();
        GeoCache::updateOrCreate(['key' => $key], ['kind' => 'geocode', 'result' => $out, 'fetched_at' => now()]);

        return $out;
    }

    /** The address at a map position (AfriGIS only; null when it isn't switched on). */
    public function reverse(float $lat, float $lng): ?array
    {
        if (! Afrigis::ready()) {
            return null;
        }
        $key = 'rev:'.round($lat, 5).','.round($lng, 5);
        if ($hit = GeoCache::where('key', $key)->where('fetched_at', '>', now()->subDays(90))->first()) {
            return $hit->result ?: null;
        }
        $r = rescue(fn () => app(Afrigis::class)->reverse($lat, $lng), false, report: false);
        if ($r === false) {
            return null;
        }
        GeoCache::updateOrCreate(['key' => $key], ['kind' => 'geocode', 'result' => $r, 'fetched_at' => now()]);

        return $r;
    }

    private function afrigis(string $q): array|null|false
    {
        try {
            return app(Afrigis::class)->geocode($q) ?? $this->osm($q);
        } catch (\Throwable $e) {
            Afrigis::connector()->mark('error', $e->getMessage());

            return $this->osm($q); // fall back to the free service
        }
    }

    /** @return array|null|false  false = the service didn't answer (not cached) */
    private function osm(string $q): array|null|false
    {
        if (! Connector::for('osm')->enabled) {
            return false;
        }
        $rows = rescue(fn () => Http::withHeaders(['User-Agent' => config('insights.user_agent')])->timeout(10)
            ->get('https://nominatim.openstreetmap.org/search', ['q' => $q, 'format' => 'jsonv2', 'countrycodes' => 'za', 'addressdetails' => 1, 'limit' => 1])
            ->throw()->json(), false, report: false);
        if ($rows === false) {
            Connector::for('osm')->mark('error', 'OpenStreetMap did not answer — check the server can reach nominatim.openstreetmap.org.');

            return false;
        }

        return $rows ? $this->fromOsm($rows[0]) : null;
    }

    private function fromOsm(array $r): ?array
    {
        if (! isset($r['lat'], $r['lon'])) {
            return null;
        }
        $a = $r['address'] ?? [];

        return [
            'lat' => (float) $r['lat'], 'lng' => (float) $r['lon'], 'label' => (string) ($r['display_name'] ?? ''),
            'house_number' => $a['house_number'] ?? null, 'road' => $a['road'] ?? null,
            'suburb' => $a['suburb'] ?? $a['neighbourhood'] ?? $a['quarter'] ?? $a['village'] ?? null,
            'town' => $a['city'] ?? $a['town'] ?? $a['municipality'] ?? null, 'province' => $a['state'] ?? null,
            'postal_code' => $a['postcode'] ?? null, 'source' => 'osm',
        ];
    }

    private function google(string $q, string $apiKey): array|null|false
    {
        $r = rescue(fn () => Http::timeout(10)->get('https://maps.googleapis.com/maps/api/geocode/json', ['address' => $q, 'region' => 'za', 'components' => 'country:ZA', 'key' => $apiKey])
            ->throw()->json(), null, report: false);
        $g = $r['results'][0] ?? null;
        if (! $g) {
            return $this->osm($q); // fall back to the free service
        }
        $part = fn ($type) => collect($g['address_components'] ?? [])->first(fn ($c) => in_array($type, $c['types'], true))['long_name'] ?? null;

        return [
            'lat' => (float) $g['geometry']['location']['lat'], 'lng' => (float) $g['geometry']['location']['lng'], 'label' => $g['formatted_address'] ?? $q,
            'house_number' => $part('street_number'), 'road' => $part('route'), 'suburb' => $part('sublocality') ?? $part('neighborhood'),
            'town' => $part('locality'), 'province' => $part('administrative_area_level_1'), 'postal_code' => $part('postal_code'), 'source' => 'google',
        ];
    }
}
