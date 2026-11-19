<?php

namespace App\Services\Insights;

use App\Models\Insights\Amenity;
use App\Models\Insights\Connector;
use App\Models\Insights\GeoCache;
use App\Models\Insights\School;
use Illuminate\Support\Facades\Http;

/**
 * Nearby places from OpenStreetMap (Overpass API, free). Each ~1km grid cell is fetched once and cached for 60 days,
 * so a busy suburb only ever costs one request.
 */
class Amenities
{
    public const CATEGORIES = [
        'shop' => 'Shopping', 'food' => 'Restaurants & cafés', 'health' => 'Hospitals & clinics', 'pharmacy' => 'Pharmacies',
        'school' => 'Schools', 'transport' => 'Transport', 'park' => 'Parks & recreation', 'fuel' => 'Fuel', 'security' => 'Police',
    ];

    /** Places within $km of a point, grouped by category with the nearest few of each. */
    public function near(float $lat, float $lng, float $km = 2.0): array
    {
        $this->ensure($lat, $lng);
        [$a, $b, $c, $d] = Geo::box($lat, $lng, $km);
        $rows = Amenity::whereBetween('lat', [$a, $b])->whereBetween('lng', [$c, $d])->get();
        $schools = School::whereBetween('lat', [$a, $b])->whereBetween('lng', [$c, $d])->get();

        $items = $rows->map(fn ($r) => ['category' => $r->category, 'subtype' => $r->subtype, 'name' => $r->name ?: ucfirst(str_replace('_', ' ', (string) $r->subtype)),
            'lat' => $r->lat, 'lng' => $r->lng, 'km' => round(Geo::km($lat, $lng, $r->lat, $r->lng), 2)])
            ->concat($schools->map(fn ($s) => ['category' => 'school', 'subtype' => $s->phase, 'name' => $s->name, 'lat' => $s->lat, 'lng' => $s->lng,
                'km' => round(Geo::km($lat, $lng, $s->lat, $s->lng), 2), 'quintile' => $s->quintile, 'sector' => $s->sector, 'no_fee' => $s->no_fee]))
            ->filter(fn ($r) => $r['km'] <= $km)->sortBy('km')->values();

        $by = [];
        foreach (self::CATEGORIES as $key => $label) {
            $list = $items->where('category', $key)->values();
            $by[$key] = ['label' => $label, 'count' => $list->count(), 'nearest' => $list->take(5)->all()];
        }
        // Walkability-style score: how much is within an easy walk (1km), weighted by usefulness.
        $weights = ['shop' => 3, 'food' => 1, 'health' => 3, 'pharmacy' => 2, 'school' => 3, 'transport' => 2, 'park' => 2, 'fuel' => 1, 'security' => 1];
        $score = 0;
        foreach ($weights as $k => $w) {
            $close = $items->where('category', $k)->where('km', '<=', 1.0)->count();
            $score += min($close, 3) / 3 * $w;
        }

        return ['radius_km' => $km, 'score' => (int) round($score / array_sum($weights) * 100), 'categories' => $by, 'points' => $items->take(200)->all()];
    }

    /** Fetch the grid cell around the point from Overpass if we haven't recently. */
    public function ensure(float $lat, float $lng): void
    {
        $osm = Connector::for('osm');
        if (! $osm->enabled) {
            return;
        }
        $cellLat = round($lat * 50) / 50; // ~2.2km cells
        $cellLng = round($lng * 50) / 50;
        $key = 'amen:'.$cellLat.','.$cellLng;
        if (GeoCache::where('key', $key)->where('fetched_at', '>', now()->subDays(60))->exists()) {
            return;
        }
        $s = $cellLat - 0.02;
        $w = $cellLng - 0.02;
        $n = $cellLat + 0.02;
        $e = $cellLng + 0.02;
        $bbox = "$s,$w,$n,$e";
        $query = '[out:json][timeout:25];('
            ."nwr[\"shop\"~\"supermarket|mall|convenience|department_store\"]($bbox);"
            ."nwr[\"amenity\"~\"hospital|clinic|doctors|pharmacy|police|fuel|restaurant|cafe|fast_food\"]($bbox);"
            ."nwr[\"leisure\"~\"park|sports_centre|fitness_centre\"]($bbox);"
            ."nwr[\"public_transport\"=\"station\"]($bbox);nwr[\"railway\"=\"station\"]($bbox);nwr[\"amenity\"=\"bus_station\"]($bbox);"
            .');out center tags 400;';
        $json = rescue(fn () => Http::withHeaders(['User-Agent' => config('insights.user_agent')])->asForm()->timeout(30)
            ->post('https://overpass-api.de/api/interpreter', ['data' => $query])->throw()->json(), null, report: false);
        if (! $json) {
            $osm->mark('error', 'OpenStreetMap (Overpass) did not answer — will retry later.');

            return;
        }
        $n = 0;
        foreach ($json['elements'] ?? [] as $el) {
            $plat = $el['lat'] ?? $el['center']['lat'] ?? null;
            $plng = $el['lon'] ?? $el['center']['lon'] ?? null;
            if ($plat === null) {
                continue;
            }
            $t = $el['tags'] ?? [];
            [$cat, $sub] = $this->classify($t);
            if (! $cat) {
                continue;
            }
            Amenity::updateOrCreate(['osm_id' => $el['type'][0].$el['id']], ['category' => $cat, 'subtype' => $sub, 'name' => $t['name'] ?? null, 'lat' => $plat, 'lng' => $plng]);
            $n++;
        }
        GeoCache::updateOrCreate(['key' => $key], ['kind' => 'amenities', 'result' => ['count' => $n], 'fetched_at' => now()]);
        $osm->mark('ok', 'Fetched '.$n.' places near '.$cellLat.', '.$cellLng, Amenity::count());
    }

    private function classify(array $t): array
    {
        $amenity = $t['amenity'] ?? null;

        return match (true) {
            isset($t['shop']) => ['shop', $t['shop']],
            in_array($amenity, ['hospital', 'clinic', 'doctors'], true) => ['health', $amenity],
            $amenity === 'pharmacy' => ['pharmacy', 'pharmacy'],
            $amenity === 'police' => ['security', 'police'],
            $amenity === 'fuel' => ['fuel', 'fuel'],
            in_array($amenity, ['restaurant', 'cafe', 'fast_food'], true) => ['food', $amenity],
            isset($t['leisure']) => ['park', $t['leisure']],
            isset($t['public_transport']) || isset($t['railway']) || $amenity === 'bus_station' => ['transport', $t['railway'] ?? $amenity ?? 'station'],
            default => [null, null],
        };
    }
}
