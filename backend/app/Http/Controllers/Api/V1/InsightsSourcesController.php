<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Insights\Connector;
use App\Models\Insights\Import;
use App\Models\Insights\Lookup;
use App\Services\Insights\Ai;
use App\Services\Insights\CrmSync;
use App\Services\Insights\DeedsLookup;
use App\Services\Insights\Geocoder;
use App\Services\Insights\Importers;
use App\Services\Insights\Rates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;

/** Insights → Data Sources (admin): switch sources on/off, paste API keys, test them, run syncs and import files. */
class InsightsSourcesController extends Controller
{
    public function index()
    {
        return [
            'connectors' => collect(config('insights.connectors'))->map(fn ($cfg, $key) => $this->present($key, $cfg))->values(),
            'imports' => Import::latest()->limit(30)->get()->map(fn ($i) => ['id' => $i->id, 'connector' => $i->connector, 'label' => $i->label, 'preset' => $i->preset,
                'status' => $i->status, 'rows' => $i->rows, 'created' => $i->created, 'updated' => $i->updated, 'skipped' => $i->skipped, 'notes' => $i->notes,
                'at' => $i->created_at->toIso8601String()]),
            'presets' => collect(Importers::ROLL_PRESETS)->map(fn ($p, $k) => ['value' => $k, 'label' => $p['label']])->values(),
            'lookups_month' => ['count' => Lookup::where('created_at', '>=', now()->startOfMonth())->count(), 'cost' => round((float) Lookup::where('created_at', '>=', now()->startOfMonth())->sum('cost'), 2)],
            'max_upload_mb' => (int) min(64, $this->iniMb('upload_max_filesize'), $this->iniMb('post_max_size')),
        ];
    }

    private function iniMb(string $key): float
    {
        $v = trim((string) ini_get($key));
        $n = (float) $v;

        return match (strtolower(substr($v, -1))) { 'g' => $n * 1024, 'm' => $n, 'k' => $n / 1024, default => $n / 1048576 } ?: 64;
    }

    private function present(string $key, array $cfg): array
    {
        $c = Connector::for($key);
        $fields = collect($cfg['fields'] ?? [])->map(fn ($label, $f) => ['name' => $f, 'label' => $label, 'secret' => (bool) preg_match('/key|secret|password|token/', $f),
            'set' => filled($c->credentials[$f] ?? null), 'value' => preg_match('/key|secret|password|token/', $f) ? null : ($c->credentials[$f] ?? ($cfg['defaults'][$f] ?? null))])->values();

        return ['key' => $key, 'name' => $cfg['name'], 'tier' => $cfg['tier'], 'kind' => $cfg['kind'], 'about' => $cfg['about'], 'fields' => $fields,
            'enabled' => $c->enabled, 'ready' => $c->ready(), 'last_sync_at' => $c->last_sync_at?->toIso8601String(), 'last_status' => $c->last_status,
            'last_message' => $c->last_message, 'records' => $c->records, 'cost' => $cfg['cost'] ?? null];
    }

    /** PUT /insights/sources/{key} {enabled, credentials: {field: value}} — blank secrets keep the saved value. */
    public function update(Request $request, string $key)
    {
        abort_unless(config('insights.connectors.'.$key), 404);
        $d = $request->validate(['enabled' => ['sometimes', 'boolean'], 'credentials' => ['nullable', 'array'], 'credentials.*' => ['nullable', 'string', 'max:2000']]);
        $c = Connector::for($key);
        $allowed = array_keys(config('insights.connectors.'.$key.'.fields', []));
        $creds = $c->credentials ?? [];
        foreach ($d['credentials'] ?? [] as $f => $v) {
            if (in_array($f, $allowed, true) && $v !== null && $v !== '') {
                $creds[$f] = trim($v);
            }
            if (in_array($f, $allowed, true) && $v === '__clear__') {
                unset($creds[$f]);
            }
        }
        $c->credentials = $creds ?: null;
        if (array_key_exists('enabled', $d)) {
            $c->enabled = $d['enabled'];
        }
        $c->save();

        return $this->present($key, config('insights.connectors.'.$key));
    }

    /** POST /insights/sources/{key}/test — check the keys / service answer. */
    public function test(string $key, DeedsLookup $deeds, Geocoder $geo, Rates $rates)
    {
        abort_unless(config('insights.connectors.'.$key), 404);
        $c = Connector::for($key);
        $result = match ($key) {
            'osm' => ($r = $geo->suggest('Church Square, Pretoria', 1)) ? ['ok' => true, 'message' => 'OpenStreetMap answered — found '.($r[0]['label'] ?? 'the test address').'.']
                : ['ok' => false, 'message' => 'OpenStreetMap did not answer (or the source is switched off).'],
            'sarb' => ($rate = $rates->fetch()) ? ['ok' => true, 'message' => 'Prime is '.$rate->prime.'% (as at '.$rate->effective_on->format('j M Y').').'] : ['ok' => false, 'message' => $c->fresh()->last_message ?? 'No answer.'],
            'google' => $this->testGoogle($c),
            'claude' => ($t = rescue(fn () => app(Ai::class)->summary('test', ['stats' => ['sales' => 3, 'median_price' => 1850000]]), null, false))
                ? ['ok' => true, 'message' => 'Claude answered: “'.mb_substr($t, 0, 140).'…”'] : ['ok' => false, 'message' => 'Claude did not answer — check the key and model.'],
            'crm' => ['ok' => true, 'message' => 'Synced: '.collect(app(CrmSync::class)->all())->map(fn ($n, $k) => $n.' '.$k)->implode(', ').'.'],
            'loom' => app(\App\Services\Insights\Loom::class)->test(),
            'afrigis' => app(\App\Services\Insights\Afrigis::class)->test(),
            'windeed', 'lightstone', 'searchworks' => $c->ready() ? $deeds->test($c) : ['ok' => false, 'message' => 'Fill in every field and switch it on first.'],
            default => ['ok' => $c->ready(), 'message' => $c->ready() ? 'Switched on.' : 'Switched off or missing keys.'],
        };
        $c->fresh()->mark($result['ok'] ? 'ok' : 'error', $result['message']);

        return $result + ['connector' => $this->present($key, config('insights.connectors.'.$key))];
    }

    private function testGoogle(Connector $c): array
    {
        if (! $c->ready()) {
            return ['ok' => false, 'message' => 'Paste the API key and switch it on first.'];
        }
        $r = rescue(fn () => Http::timeout(10)->get('https://maps.googleapis.com/maps/api/geocode/json', ['address' => 'Church Square, Pretoria', 'key' => $c->cred('api_key')])->json(), [], false);

        return ($r['status'] ?? '') === 'OK' ? ['ok' => true, 'message' => 'Google Maps answered — geocoding works.']
            : ['ok' => false, 'message' => 'Google said: '.($r['error_message'] ?? $r['status'] ?? 'no answer')];
    }

    /** POST /insights/sources/loom/explore {path} — see LOOM's raw answer, to check field names against its data models. */
    public function exploreLoom(Request $request, \App\Services\Insights\Loom $loom)
    {
        $d = $request->validate(['path' => ['required', 'string', 'max:500', 'regex:/^\/?[^\s]*$/']]);
        abort_if(preg_match('#^https?://#i', $d['path']), 422, 'Enter only the path after the base URL, e.g. /properties/search?address=…');

        return $loom->explore($d['path']);
    }

    /** POST /insights/sources/afrigis/explore {path} — any AfriGIS GET (e.g. /geocode/api/v4/address?query=…) with its raw answer. */
    public function exploreAfrigis(Request $request, \App\Services\Insights\Afrigis $afrigis)
    {
        $d = $request->validate(['path' => ['required', 'string', 'max:500', 'regex:/^\/?[^\s]*$/']]);
        abort_if(preg_match('#^https?://#i', $d['path']), 422, 'Enter only the path after https://afrigis.services, e.g. /geocode/api/v4/address?query=…');

        return $afrigis->explore($d['path']);
    }

    /** POST /insights/imports (file, kind, preset, municipality, year, level, area_kind, name_field) */
    public function import(Request $request, Importers $importers)
    {
        $d = $request->validate([
            'kind' => ['required', Rule::in(Importers::KINDS)],
            'file' => ['required', 'file', 'max:65536'],
            'preset' => ['nullable', Rule::in(array_keys(Importers::ROLL_PRESETS))], 'municipality' => ['nullable', 'string', 'max:160'],
            'year' => ['nullable', 'integer', 'between:2000,2100'], 'roll' => ['nullable', 'string', 'max:60'],
            'level' => ['nullable', Rule::in(['municipality', 'ward', 'district', 'main_place'])],
            'area_kind' => ['nullable', Rule::in(['suburb', 'ward', 'precinct', 'municipality', 'township'])], 'name_field' => ['nullable', 'string', 'max:60'],
        ]);
        $ext = strtolower($request->file('file')->getClientOriginalExtension());
        abort_unless($d['kind'] === 'boundaries' ? in_array($ext, ['json', 'geojson'], true) : in_array($ext, ['csv', 'txt'], true), 422,
            $d['kind'] === 'boundaries' ? 'Upload a GeoJSON file (.geojson or .json).' : 'Upload a CSV file. In Excel use File → Save As → CSV.');
        if ($d['kind'] === 'valuation_roll' && ($d['preset'] ?? 'other') === 'other') {
            abort_unless(filled($d['municipality'] ?? null), 422, 'Enter the municipality\'s name.');
        }
        $import = $importers->run($d['kind'], $request->file('file')->getRealPath(), array_filter([
            'preset' => $d['preset'] ?? null, 'municipality' => $d['municipality'] ?? null, 'year' => $d['year'] ?? null, 'roll' => $d['roll'] ?? null,
            'level' => $d['level'] ?? null, 'kind' => $d['area_kind'] ?? null, 'name_field' => $d['name_field'] ?? null,
            'label' => $request->file('file')->getClientOriginalName(),
        ]), $request->user()->id);

        return $import;
    }
}
