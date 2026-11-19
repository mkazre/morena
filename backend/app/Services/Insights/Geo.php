<?php

namespace App\Services\Insights;

/** Small geometry helpers (no GIS extension needed — works on MySQL and SQLite). */
class Geo
{
    /** Great-circle distance in km. */
    public static function km(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $r * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /** [minLat, maxLat, minLng, maxLng] around a point — for a cheap indexed pre-filter before km(). */
    public static function box(float $lat, float $lng, float $km): array
    {
        $dLat = $km / 111.32;
        $dLng = $km / (111.32 * max(cos(deg2rad($lat)), 0.01));

        return [$lat - $dLat, $lat + $dLat, $lng - $dLng, $lng + $dLng];
    }

    /** Is the point inside a GeoJSON Polygon / MultiPolygon geometry? (ray casting, holes respected) */
    public static function inside(float $lat, float $lng, ?array $geometry): bool
    {
        if (! $geometry || ! isset($geometry['type'], $geometry['coordinates'])) {
            return false;
        }
        $polys = $geometry['type'] === 'MultiPolygon' ? $geometry['coordinates'] : ($geometry['type'] === 'Polygon' ? [$geometry['coordinates']] : []);
        foreach ($polys as $rings) {
            if (! $rings || ! self::inRing($lat, $lng, $rings[0])) {
                continue;
            }
            $inHole = false;
            foreach (array_slice($rings, 1) as $hole) {
                $inHole = $inHole || self::inRing($lat, $lng, $hole);
            }
            if (! $inHole) {
                return true;
            }
        }

        return false;
    }

    private static function inRing(float $lat, float $lng, array $ring): bool
    {
        $in = false;
        $n = count($ring);
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            [$xi, $yi] = $ring[$i];
            [$xj, $yj] = $ring[$j];
            if ((($yi > $lat) !== ($yj > $lat)) && ($lng < ($xj - $xi) * ($lat - $yi) / (($yj - $yi) ?: 1e-12) + $xi)) {
                $in = ! $in;
            }
        }

        return $in;
    }

    /** Bounding box [minLng, minLat, maxLng, maxLat] and centre of a GeoJSON geometry. */
    public static function bounds(array $geometry): array
    {
        $pts = [];
        array_walk_recursive($geometry['coordinates'], function ($v) use (&$pts) { $pts[] = $v; });
        $lngs = $lats = [];
        for ($i = 0; $i + 1 < count($pts); $i += 2) {
            $lngs[] = $pts[$i];
            $lats[] = $pts[$i + 1];
        }
        if (! $lngs) {
            return [null, null, null];
        }
        $bbox = [min($lngs), min($lats), max($lngs), max($lats)];

        return [$bbox, ($bbox[1] + $bbox[3]) / 2, ($bbox[0] + $bbox[2]) / 2];
    }

    /** Median of a list of numbers. */
    public static function median(array $values): ?float
    {
        $v = array_values(array_filter($values, fn ($x) => $x !== null));
        sort($v);
        $n = count($v);
        if (! $n) {
            return null;
        }

        return $n % 2 ? (float) $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
    }

    /** Percentile (0–100) of a list of numbers. */
    public static function percentile(array $values, float $p): ?float
    {
        $v = array_values(array_filter($values, fn ($x) => $x !== null));
        sort($v);
        $n = count($v);
        if (! $n) {
            return null;
        }
        $idx = ($p / 100) * ($n - 1);
        $lo = (int) floor($idx);
        $hi = (int) ceil($idx);

        return $v[$lo] + ($v[$hi] - $v[$lo]) * ($idx - $lo);
    }

    /** "Garsfontein" ← " garsfontein ext 10 " — tidy suburb names so sources match. */
    public static function suburb(?string $s): ?string
    {
        $s = trim(preg_replace('/\s+/', ' ', (string) $s));

        return $s === '' ? null : mb_convert_case($s, MB_CASE_TITLE);
    }
}
