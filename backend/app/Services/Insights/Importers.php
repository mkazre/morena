<?php

namespace App\Services\Insights;

use App\Models\Insights\Area;
use App\Models\Insights\Census;
use App\Models\Insights\Connector;
use App\Models\Insights\Crime;
use App\Models\Insights\Import;
use App\Models\Insights\School;
use App\Models\Insights\Valuation;

/**
 * Imports the free public datasets. Every importer reads the file row by row (municipal rolls can have close to a
 * million lines), recognises columns by the many names municipalities and departments use, and records the outcome.
 *
 * Big files: upload them with cPanel File Manager and run `php artisan insights:import {kind} {path}` from a cron.
 */
class Importers
{
    public const KINDS = ['valuation_roll', 'crime', 'census', 'schools', 'boundaries'];

    /** Valuation-roll presets: municipality name, roll name, and extra column names that municipality uses. */
    public const ROLL_PRESETS = [
        'cape_town' => ['label' => 'City of Cape Town (GV2025)', 'municipality' => 'City of Cape Town', 'roll' => 'GV2025', 'year' => 2025, 'province' => 'Western Cape'],
        'johannesburg' => ['label' => 'City of Johannesburg', 'municipality' => 'City of Johannesburg', 'roll' => 'GV', 'year' => 2023, 'province' => 'Gauteng'],
        'tshwane' => ['label' => 'City of Tshwane', 'municipality' => 'City of Tshwane', 'roll' => 'GV', 'year' => 2024, 'province' => 'Gauteng'],
        'ekurhuleni' => ['label' => 'City of Ekurhuleni', 'municipality' => 'City of Ekurhuleni', 'roll' => 'GV', 'year' => 2025, 'province' => 'Gauteng'],
        'ethekwini' => ['label' => 'eThekwini (Durban)', 'municipality' => 'eThekwini Metropolitan', 'roll' => 'GV', 'year' => 2023, 'province' => 'KwaZulu-Natal'],
        'other' => ['label' => 'Other municipality', 'municipality' => null, 'roll' => 'GV', 'year' => null, 'province' => null],
    ];

    /** Column names seen in SA valuation rolls (lower-case, punctuation removed). */
    private const ROLL_COLUMNS = [
        'sg_code' => ['sg code', 'sg21', '21 digit', 'lis key', 'property key', 'sgcode', 'sg 21 code'],
        'erf' => ['erf', 'erf no', 'erf number', 'erfno', 'stand', 'stand no', 'stand number', 'property no', 'lot'],
        'portion' => ['portion', 'ptn', 'portion no', 'remainder'],
        'township' => ['township', 'allotment', 'suburb', 'town', 'area name', 'allotment area', 'township name'],
        'scheme' => ['scheme', 'scheme name', 'sectional scheme', 'ss name', 'sectional title scheme', 'complex name'],
        'scheme_number' => ['scheme number', 'ss number', 'scheme no', 'ss no'],
        'unit' => ['unit', 'section', 'section no', 'unit no', 'section number', 'flat no'],
        'address' => ['address', 'street address', 'physical address', 'property address', 'situated at', 'location'],
        'street_number' => ['street no', 'street number', 'house no'],
        'street' => ['street', 'street name', 'road'],
        'market_value' => ['market value', 'municipal value', 'valuation', 'value', 'total value', 'land and improvements', 'property value', 'mv'],
        'category' => ['category', 'rating category', 'use category', 'property category', 'usage'],
        'extent' => ['extent', 'size', 'erf size', 'extent m2', 'area m2', 'land area', 'extent sqm', 'registered extent'],
        'postal_code' => ['postal code', 'postcode'],
    ];

    public function __construct(private PropertyResolver $resolver) {}

    // ---- reading ------------------------------------------------------------------------------------------------

    /** Yields header-keyed rows from a CSV, whatever delimiter / encoding Excel used. */
    public static function read(string $path): \Generator
    {
        $h = fopen($path, 'r');
        if (! $h) {
            return;
        }
        $first = (string) fgets($h);
        $first = preg_replace('/^\xEF\xBB\xBF/', '', $first);
        $delimiter = collect([',', ';', "\t", '|'])->sortByDesc(fn ($d) => substr_count($first, $d))->first();
        $conv = fn ($v) => mb_check_encoding((string) $v, 'UTF-8') ? trim((string) $v) : trim(mb_convert_encoding((string) $v, 'UTF-8', 'Windows-1252'));
        $head = array_map(fn ($x) => self::norm($conv($x)), str_getcsv(rtrim($first, "\r\n"), $delimiter, '"', ''));
        while (($row = fgetcsv($h, 0, $delimiter, '"', '')) !== false) {
            if ($row === [null] || implode('', $row) === '') {
                continue;
            }
            $out = [];
            foreach ($head as $i => $k) {
                $out[$k] = $conv($row[$i] ?? '');
            }
            yield $out;
        }
        fclose($h);
    }

    public static function norm(string $s): string
    {
        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($s))));
    }

    /** First non-empty value among the column aliases. */
    private static function pick(array $row, array $aliases): ?string
    {
        foreach ($aliases as $a) {
            if (isset($row[$a]) && $row[$a] !== '') {
                return $row[$a];
            }
        }

        return null;
    }

    public static function money(?string $v): ?float
    {
        if ($v === null) {
            return null;
        }
        $clean = preg_replace('/[^\d.,-]/', '', $v);
        // "1 234 567,00" / "1,234,567.00" / "1234567"
        if (preg_match('/,\d{2}$/', $clean) && ! str_contains($clean, '.')) {
            $clean = str_replace(',', '.', $clean);
        }
        $clean = str_replace(',', '', $clean);

        return is_numeric($clean) ? (float) $clean : null;
    }

    // ---- importers ----------------------------------------------------------------------------------------------

    public function run(string $kind, string $path, array $opts = [], ?int $userId = null): Import
    {
        abort_unless(in_array($kind, self::KINDS, true), 422, 'Unknown import type.');
        @set_time_limit(0);
        $import = Import::create(['connector' => $kind, 'label' => $opts['label'] ?? basename($path), 'preset' => $opts['preset'] ?? null, 'status' => 'running', 'user_id' => $userId]);
        try {
            $counts = match ($kind) {
                'valuation_roll' => $this->roll($path, $opts, $import),
                'crime' => $this->crime($path),
                'census' => $this->census($path, $opts),
                'schools' => $this->schools($path),
                'boundaries' => $this->boundaries($path, $opts),
            };
            $import->update($counts + ['status' => 'done']);
            Connector::for($kind)->mark('ok', $import->label.': '.$counts['created'].' new, '.$counts['updated'].' updated, '.$counts['skipped'].' skipped', $this->total($kind));
        } catch (\Throwable $e) {
            $import->update(['status' => 'failed', 'notes' => mb_substr($e->getMessage(), 0, 1000)]);
            Connector::for($kind)->mark('error', $e->getMessage());
            throw $e;
        }

        return $import->fresh();
    }

    private function total(string $kind): int
    {
        return match ($kind) {
            'valuation_roll' => Valuation::count(), 'crime' => Crime::count(), 'census' => Census::count(),
            'schools' => School::count(), 'boundaries' => Area::count(),
        };
    }

    /** Municipal valuation roll: one property per line, with its market value for the roll year. */
    private function roll(string $path, array $opts, Import $import): array
    {
        $preset = self::ROLL_PRESETS[$opts['preset'] ?? 'other'] ?? self::ROLL_PRESETS['other'];
        $municipality = $opts['municipality'] ?? $preset['municipality'] ?? 'Unknown municipality';
        $year = (int) ($opts['year'] ?? $preset['year'] ?? now()->year);
        $rollName = $opts['roll'] ?? $preset['roll'];
        $c = ['rows' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0];
        $cols = collect(self::ROLL_COLUMNS)->map(fn ($aliases) => array_map([self::class, 'norm'], $aliases))->all();
        foreach (self::read($path) as $row) {
            $c['rows']++;
            $value = self::money(self::pick($row, $cols['market_value']));
            $erf = self::pick($row, $cols['erf']);
            $address = self::pick($row, $cols['address']) ?? trim((self::pick($row, $cols['street_number']) ?? '').' '.(self::pick($row, $cols['street']) ?? '')) ?: null;
            $sg = self::pick($row, $cols['sg_code']);
            if (! $value || (! $erf && ! $address && ! $sg)) {
                $c['skipped']++;

                continue;
            }
            $place = self::pick($row, $cols['township']);
            $extent = self::money(self::pick($row, $cols['extent']));
            $before = \App\Models\Insights\Property::count();
            $p = $this->resolver->resolve([
                'sg_code' => $sg ? preg_replace('/\s+/', '', $sg) : null, 'erf' => $erf, 'portion' => self::pick($row, $cols['portion']),
                'township' => $place, 'suburb' => $place, 'scheme' => self::pick($row, $cols['scheme']), 'scheme_number' => self::pick($row, $cols['scheme_number']),
                'unit' => self::pick($row, $cols['unit']), 'address' => $address, 'municipality' => $municipality, 'province' => $preset['province'] ?? null,
                'postal_code' => self::pick($row, $cols['postal_code']), 'land_m2' => $extent ? (int) $extent : null,
            ], 'roll', $rollName.'-'.$year);
            Valuation::updateOrCreate(['property_id' => $p->id, 'municipality' => $municipality, 'roll_year' => $year],
                ['roll_name' => $rollName, 'market_value' => $value, 'category' => self::pick($row, $cols['category']), 'extent_m2' => $extent ? (int) $extent : null, 'import_ref' => (string) $import->id]);
            if (! $p->municipal_roll_year || $p->municipal_roll_year <= $year) {
                $p->forceFill(['municipal_value' => $value, 'municipal_roll_year' => $year, 'municipal_category' => self::pick($row, $cols['category'])])->save();
            }
            \App\Models\Insights\Property::count() > $before ? $c['created']++ : $c['updated']++;
        }

        return $c;
    }

    /**
     * DataFirst (UCT) "SAPS Annual Crime Records" columns → crime categories. Each row is one police station for one
     * financial year. Subtotal lines that would double-count are labelled "(part of aggravated robbery)" or "(total)".
     */
    public const SAPS_COLUMNS = [
        'murder' => 'Murder', 'attempted_murder' => 'Attempted murder', 'assault_gbh' => 'Assault with grievous bodily harm', 'common_assault' => 'Common assault',
        'aggr_robbery' => 'Robbery with aggravating circumstances', 'common_robbery' => 'Common robbery',
        'carjacking' => 'Carjacking (part of aggravated robbery)', 'truck_hijacking' => 'Truck hijacking (part of aggravated robbery)',
        'robbery_res' => 'Robbery at residential premises (part of aggravated robbery)', 'robbery_nonres' => 'Robbery at non-residential premises (part of aggravated robbery)',
        'bank_robbery' => 'Bank robbery (part of aggravated robbery)', 'cash_transit_robbery' => 'Cash-in-transit robbery (part of aggravated robbery)',
        'rape' => 'Rape', 'sexual_assault' => 'Sexual assault', 'attempted_sexoff' => 'Attempted sexual offences', 'contact_sexoff' => 'Contact sexual offences',
        'sexual_offences' => 'Sexual offences (total)', 'police_detected_sexoff' => 'Sexual offences detected by police', 'kidnapping' => 'Kidnapping',
        'burglary_res' => 'Burglary at residential premises', 'burglary_nonres' => 'Burglary at non-residential premises', 'vehicle_theft' => 'Theft of motor vehicle',
        'theft_from_vehicle' => 'Theft out of or from motor vehicle', 'stock_theft' => 'Stock theft', 'other_theft' => 'All theft not mentioned elsewhere',
        'shoplifting' => 'Shoplifting', 'commercial_crime' => 'Commercial crime', 'arson' => 'Arson', 'malicious_damage' => 'Malicious damage to property',
        'illegal_firearms' => 'Illegal possession of firearms and ammunition', 'drug_crime' => 'Drug-related crime', 'dui' => 'Driving under the influence',
    ];

    /**
     * SAPS crime statistics. Reads three layouts:
     *  - DataFirst station-year rows (year, station, …, one column per crime type) — also records each station's position;
     *  - long rows (station, category, year/period, count);
     *  - SAPS's wide sheets (station, category, then one column per financial year).
     */
    private function crime(string $path): array
    {
        $c = ['rows' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0];
        $stations = [];
        $batch = [];
        $now = now();
        $sapsCols = [];
        foreach (self::SAPS_COLUMNS as $key => $label) {
            $sapsCols[self::norm($key)] = $label;
        }
        foreach (self::read($path) as $row) {
            $c['rows']++;
            $station = self::pick($row, ['station', 'police station', 'precinct', 'policing precinct', 'station name']);
            $category = self::pick($row, ['category', 'crime category', 'crime', 'crime type', 'subcategory']);
            $province = self::pick($row, ['province', 'prov']);
            if (! $station) {
                $c['skipped']++;

                continue;
            }
            $station = Geo::suburb($station);
            $records = []; // [category, period, count]
            if (! $category && array_intersect_key($row, $sapsCols)) {
                $period = self::pick($row, ['year', 'fiscal year', 'financial year', 'period', 'fy']);
                foreach ($sapsCols as $k => $label) {
                    if (isset($row[$k]) && $row[$k] !== '') {
                        $records[] = [$label, $period, $row[$k]];
                    }
                }
                // Remember where the station is: properties then use their nearest station's figures.
                $lat = self::coordinate(self::pick($row, ['latitude', 'lat']));
                $lng = self::coordinate(self::pick($row, ['longitude', 'long', 'lng', 'lon']));
                if ($lat && $lng && abs($lat) > 0.1 && ! isset($stations[$station])) {
                    $stations[$station] = [$lat, $lng, self::pick($row, ['loc mn', 'local municipality']), self::pick($row, ['dc mn', 'district municipality'])];
                }
            } elseif ($category) {
                if (($count = self::pick($row, ['count', 'total', 'value', 'number', 'cases'])) !== null && ($p = self::pick($row, ['period', 'year', 'financial year', 'fy']))) {
                    $records[] = [$category, $p, $count];
                } else {
                    foreach ($row as $k => $v) {
                        if (preg_match('/(20\d{2})\D+(20\d{2})/', $k) || preg_match('/^(20\d{2})$/', $k)) {
                            $records[] = [$category, $k, $v];
                        }
                    }
                }
            }
            if (! $records) {
                $c['skipped']++;

                continue;
            }
            foreach ($records as [$cat, $period, $count]) {
                $n = self::money((string) $count); // "NA" → skipped
                if ($n === null) {
                    continue;
                }
                [$label, $endYear] = self::financialYear((string) $period);
                $batch[] = ['precinct' => mb_substr($station, 0, 120), 'category' => mb_substr(trim($cat), 0, 160), 'period' => $label, 'province' => $province,
                    'year' => $endYear, 'count' => (int) round($n), 'created_at' => $now, 'updated_at' => $now];
            }
            if (count($batch) >= 500) {
                $c['created'] += $this->flushCrime($batch);
            }
        }
        $c['created'] += $this->flushCrime($batch);
        foreach ($stations as $name => [$lat, $lng, $local, $district]) {
            Area::updateOrCreate(['kind' => 'precinct', 'name' => $name, 'code' => null],
                ['lat' => $lat, 'lng' => $lng, 'municipality' => $local ?: $district, 'town' => $district]);
        }

        return $c;
    }

    /** Saves crime counts in one statement per 500 (a full SAPS file is ~780 000 figures). Re-importing updates in place. */
    private function flushCrime(array &$batch): int
    {
        if (! $batch) {
            return 0;
        }
        // Last value wins when the same station/category/period appears twice in one batch.
        $rows = array_values(collect($batch)->keyBy(fn ($r) => $r['precinct'].'|'.$r['category'].'|'.$r['period'])->all());
        Crime::query()->upsert($rows, ['precinct', 'category', 'period'], ['province', 'year', 'count', 'updated_at']);
        $batch = [];

        return count($rows);
    }

    /** GPS value written with a decimal comma ("-32,5967545") or point. */
    public static function coordinate(?string $v): ?float
    {
        $v = trim((string) $v);
        if ($v === '' || ! preg_match('/^-?\d+([.,]\d+)?$/', $v)) {
            return null;
        }

        return (float) str_replace(',', '.', $v);
    }

    /** "2024/2025", "2024/25", "April 2024 to March 2025", "2025" → ["2024/2025", 2025] */
    public static function financialYear(string $period): array
    {
        preg_match_all('/\d{4}|(?<=\/)\d{2}\b/', $period, $m);
        $years = array_map(fn ($y) => strlen($y) === 2 ? (int) ('20'.$y) : (int) $y, $m[0]);
        if (! $years) {
            $years = [(int) now()->year];
        }
        $end = end($years);

        return [count($years) > 1 ? $years[0].'/'.$end : (string) $end, $end];
    }

    /** Census 2022 profiles: a code and name per municipality / ward, every other numeric column kept as data. */
    private function census(string $path, array $opts): array
    {
        $level = $opts['level'] ?? 'municipality';
        $c = ['rows' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0];
        foreach (self::read($path) as $row) {
            $c['rows']++;
            $code = self::pick($row, ['code', 'ward code', 'ward id', 'wardid', 'municipal code', 'mun code', 'cat b', 'district code', 'geo code', 'id']);
            $name = self::pick($row, ['name', 'municipality', 'ward', 'ward name', 'municipality name', 'place name', 'area']) ?? $code;
            if (! $code) {
                $c['skipped']++;

                continue;
            }
            $data = [];
            foreach ($row as $k => $v) {
                $n = self::money($v);
                if ($n !== null && ! in_array($k, ['code', 'ward code', 'ward id', 'wardid', 'id'], true)) {
                    $data[str_replace(' ', '_', $k)] = $n;
                }
            }
            $rec = Census::updateOrCreate(['level' => $level, 'code' => $code, 'year' => (int) ($opts['year'] ?? 2022)], ['name' => $name, 'data' => $data]);
            $rec->wasRecentlyCreated ? $c['created']++ : $c['updated']++;
        }

        return $c;
    }

    /** DBE schools masterlist (EMIS). */
    private function schools(string $path): array
    {
        $c = ['rows' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0];
        foreach (self::read($path) as $row) {
            $c['rows']++;
            $emis = self::pick($row, ['natemis', 'emis', 'emis number', 'emis no', 'nat emis']);
            $name = self::pick($row, ['institution name', 'school name', 'name', 'official institution name']);
            $lat = self::money(self::pick($row, ['gis lat', 'latitude', 'lat', 'gis latitude']));
            $lng = self::money(self::pick($row, ['gis long', 'longitude', 'long', 'lng', 'gis longitude']));
            if (! $emis || ! $name) {
                $c['skipped']++;

                continue;
            }
            $fee = mb_strtolower((string) self::pick($row, ['nofeeschool', 'no fee school', 'no fee']));
            $rec = School::updateOrCreate(['emis' => $emis], [
                'name' => mb_convert_case($name, MB_CASE_TITLE), 'sector' => mb_strtolower((string) self::pick($row, ['sector'])) ?: null,
                'phase' => self::pick($row, ['phase ped', 'phase', 'school phase']), 'quintile' => (int) self::money(self::pick($row, ['quintile'])) ?: null,
                'no_fee' => $fee === '' ? null : in_array($fee, ['yes', 'y', '1', 'true'], true),
                'learners' => (int) self::money(self::pick($row, ['learners', 'learners 2024', 'learners 2025', 'number of learners'])) ?: null,
                'suburb' => self::pick($row, ['suburb', 'town city', 'township village']), 'town' => self::pick($row, ['town city', 'town', 'city']),
                'province' => self::pick($row, ['province']), 'lat' => $lat && abs($lat) > 0.1 ? $lat : null, 'lng' => $lng && abs($lng) > 0.1 ? $lng : null,
            ]);
            $rec->wasRecentlyCreated ? $c['created']++ : $c['updated']++;
        }

        return $c;
    }

    /** GeoJSON FeatureCollection of suburbs / wards / police precincts. */
    private function boundaries(string $path, array $opts): array
    {
        $json = json_decode((string) file_get_contents($path), true);
        abort_unless(is_array($json) && isset($json['features']), 422, 'That file isn\'t GeoJSON (a FeatureCollection).');
        $kind = $opts['kind'] ?? 'suburb';
        $field = $opts['name_field'] ?? null;
        $c = ['rows' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0];
        foreach ($json['features'] as $f) {
            $c['rows']++;
            $props = array_change_key_case($f['properties'] ?? [], CASE_LOWER);
            $name = $field ? ($props[mb_strtolower($field)] ?? null)
                : collect(['name', 'sp_name', 'mp_name', 'suburb', 'compstnnam', 'station', 'ward_name', 'wardlabel', 'ward_id', 'wardid', 'mun_name'])->map(fn ($k) => $props[$k] ?? null)->first(fn ($v) => filled($v));
            $geometry = $f['geometry'] ?? null;
            if (! $name || ! $geometry || ! in_array($geometry['type'] ?? '', ['Polygon', 'MultiPolygon'], true)) {
                $c['skipped']++;

                continue;
            }
            [$bbox, $lat, $lng] = Geo::bounds($geometry);
            $code = $props['ward_id'] ?? $props['wardid'] ?? $props['sp_code'] ?? $props['code'] ?? null;
            $rec = Area::updateOrCreate(['kind' => $kind, 'name' => $kind === 'ward' ? (string) $name : Geo::suburb((string) $name), 'code' => $code ? (string) $code : null], [
                'town' => $props['mp_name'] ?? $props['town'] ?? null, 'municipality' => $props['mun_name'] ?? $props['municipality'] ?? null,
                'province' => $props['pr_name'] ?? $props['province'] ?? null, 'lat' => $lat, 'lng' => $lng, 'bbox' => $bbox, 'geometry' => json_encode($geometry),
            ]);
            $rec->wasRecentlyCreated ? $c['created']++ : $c['updated']++;
        }

        return $c;
    }
}
