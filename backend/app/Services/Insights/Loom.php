<?php

namespace App\Services\Insights;

use App\Models\Insights\Connector;
use App\Models\Insights\Lookup;
use App\Models\Insights\Property;
use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * LOOM Property Insights (loom.co.za) API Gateway.
 *
 * LOOM's API library is documented for account holders only, and its platform signs in with Microsoft Azure AD (B2B/B2C).
 * So everything specific is configuration (Insights → Data Sources → LOOM): the base URL, the sign-in method and the
 * endpoint paths from LOOM's docs. Supported sign-in methods:
 *   key      — an API / subscription key sent in a header (Azure API Management: Ocp-Apim-Subscription-Key)
 *   oauth    — Azure AD client credentials (client ID + secret + token URL + scope)
 *   password — your LOOM username and password (Azure AD B2C resource-owner flow, as other CRMs integrate)
 * A subscription key can be combined with oauth / password, as Azure API gateways often require both.
 *
 * Answers are read whatever LOOM names its fields: transfers (date + price) become sales history, an SG code / extent
 * fills the property, and an estimated value is kept as LOOM's valuation. An API explorer on the Data Sources page shows
 * the raw answers, so field mappings can be checked against LOOM's data models.
 */
class Loom
{
    public function __construct(private DeedsLookup $deeds) {}

    public static function connector(): Connector
    {
        return Connector::for('loom');
    }

    /** Has enough for its chosen sign-in method (used by Connector::ready()). */
    public static function configured(Connector $c): bool
    {
        return match (strtolower(trim((string) $c->cred('auth_mode')))) {
            'key' => filled($c->cred('subscription_key')),
            'oauth' => filled($c->cred('client_id')) && filled($c->cred('client_secret')) && filled($c->cred('token_url')),
            'password' => filled($c->cred('username')) && filled($c->cred('password')) && filled($c->cred('token_url')) && filled($c->cred('client_id')),
            default => false,
        };
    }

    // ---- HTTP -----------------------------------------------------------------------------------------------

    public function http(?Connector $c = null): PendingRequest
    {
        $c ??= self::connector();
        $http = Http::baseUrl(rtrim((string) $c->cred('base_url'), '/'))->timeout(30)->acceptJson()
            ->withHeaders(['User-Agent' => config('insights.user_agent')]);
        if (filled($c->cred('subscription_key'))) {
            $http = $http->withHeaders([(string) ($c->cred('key_header') ?: 'Ocp-Apim-Subscription-Key') => (string) $c->cred('subscription_key')]);
        }
        if (in_array(strtolower((string) $c->cred('auth_mode')), ['oauth', 'password'], true)) {
            $http = $http->withToken($this->token($c));
        }

        return $http;
    }

    /** Azure AD / B2C access token, cached until shortly before it expires. */
    public function token(?Connector $c = null, bool $fresh = false): string
    {
        $c ??= self::connector();
        $mode = strtolower((string) $c->cred('auth_mode'));
        $key = 'loom-token:'.md5($mode.'|'.$c->cred('client_id').'|'.$c->cred('username').'|'.$c->cred('token_url'));
        if ($fresh) {
            Cache::forget($key);
        }
        if ($t = Cache::get($key)) {
            return $t;
        }
        $form = ['client_id' => $c->cred('client_id'), 'scope' => $c->cred('scope') ?: 'openid offline_access'];
        $form += $mode === 'password'
            ? ['grant_type' => 'password', 'username' => $c->cred('username'), 'password' => $c->cred('password'), 'response_type' => 'token id_token']
            : ['grant_type' => 'client_credentials', 'client_secret' => $c->cred('client_secret')];
        if ($mode === 'password' && filled($c->cred('client_secret'))) {
            $form['client_secret'] = $c->cred('client_secret');
        }
        $res = Http::asForm()->timeout(20)->post((string) $c->cred('token_url'), array_filter($form, fn ($v) => $v !== null && $v !== ''));
        if (! $res->successful()) {
            $msg = $res->json('error_description') ?? $res->json('error') ?? ('HTTP '.$res->status());
            throw new \RuntimeException('LOOM sign-in failed: '.mb_substr((string) $msg, 0, 200));
        }
        $token = $res->json('access_token') ?? $res->json('id_token');
        if (! $token) {
            throw new \RuntimeException('LOOM sign-in answered without an access token.');
        }
        Cache::put($key, $token, now()->addSeconds(max(60, (int) $res->json('expires_in', 3600) - 120)));

        return $token;
    }

    /** Fill {placeholders} in a configured path from a property's details. */
    public static function path(?string $template, array $values): ?string
    {
        if (! filled($template)) {
            return null;
        }
        $path = preg_replace_callback('/\{(\w+)\}/', fn ($m) => rawurlencode((string) ($values[$m[1]] ?? '')), $template);

        return '/'.ltrim($path, '/');
    }

    private function values(Property $p): array
    {
        return ['id' => $p->sources['loom_id'] ?? null, 'sg_code' => $p->sg_code, 'erf' => $p->erf, 'portion' => $p->portion,
            'township' => $p->township ?: $p->suburb, 'suburb' => $p->suburb, 'town' => $p->town, 'scheme' => $p->scheme?->name, 'unit' => $p->unit,
            'address' => $p->address ?: trim($p->street_number.' '.$p->street.', '.$p->suburb, ' ,'), 'lat' => $p->lat, 'lng' => $p->lng];
    }

    // ---- what the app uses -----------------------------------------------------------------------------------

    /** Sign in and make a harmless request: proves the keys work. */
    public function test(): array
    {
        $c = self::connector();
        if (! $c->ready()) {
            return ['ok' => false, 'message' => 'Fill in the base URL, the sign-in method (key, oauth or password) and that method\'s details, then switch it on.'];
        }
        try {
            if (in_array(strtolower((string) $c->cred('auth_mode')), ['oauth', 'password'], true)) {
                $this->token($c, fresh: true);
            }
            $probe = self::path($c->cred('search_path'), ['address' => 'Church Square, Pretoria', 'suburb' => 'Pretoria', 'town' => 'Pretoria']) ?? '/';
            $res = $this->http($c)->get($probe);
            $ok = $res->status() < 500 && ! in_array($res->status(), [401, 403], true);

            return ['ok' => $ok, 'message' => $ok ? 'Signed in to LOOM — the API answered (HTTP '.$res->status().').'
                : 'LOOM refused the request (HTTP '.$res->status().'). Check the key / sign-in details and the paths.'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => mb_substr($e->getMessage(), 0, 300)];
        }
    }

    /**
     * Pull LOOM's data for a property: find it (SG code → erf → address), then merge transfers, SG code, extent and LOOM's
     * valuation into the insights record. Every call is logged for billing.
     */
    public function enrich(Property $p, ?User $by = null): array
    {
        $c = self::connector();
        if (! $c->ready()) {
            return ['ok' => false, 'message' => 'LOOM isn\'t switched on yet. Add your LOOM API details under Insights → Data Sources.'];
        }
        $log = ['connector' => 'loom', 'property_id' => $p->id, 'user_id' => $by?->id, 'created_at' => now(), 'cost' => 0];
        try {
            $v = $this->values($p);
            $json = null;
            // 1) Direct property call when we already know LOOM's id or the SG code.
            if (($v['id'] || $v['sg_code']) && ($path = self::path($c->cred('property_path'), $v))) {
                $json = $this->http($c)->get($path)->throw()->json();
            }
            // 2) Otherwise search, then open the best match.
            if (! $json && ($path = self::path($c->cred('search_path'), $v))) {
                $found = $this->http($c)->get($path)->throw()->json();
                $match = $this->bestMatch((array) $found, $p);
                if ($match) {
                    $id = $this->pick($match, ['id', 'propertyId', 'property_id', 'loomId', 'key', 'propertyKey']);
                    $sg = $this->pick($match, ['sgCode', 'sg_code', 'sg21', 'sgKey', 'lpi', 'surveyorGeneralCode']);
                    if (($id || $sg) && ($path2 = self::path($c->cred('property_path'), ['id' => $id, 'sg_code' => $sg] + $v))) {
                        $json = $this->http($c)->get($path2)->throw()->json();
                    }
                    $json ??= $match;
                    $this->remember($p, $id, $sg);
                }
            }
            if (! $json) {
                Lookup::create($log + ['query' => 'not found: '.mb_substr((string) $v['address'], 0, 200), 'status' => 'not_found']);

                return ['ok' => false, 'message' => 'LOOM has no match for this property. Add the erf number or SG code and try again.'];
            }
            $json = (array) $json;
            $this->remember($p, $this->pick($json, ['id', 'propertyId', 'property_id', 'loomId']), $this->pick($json, ['sgCode', 'sg_code', 'sg21', 'lpi']));
            $added = $this->deeds->merge($p, $json, 'loom');
            $value = $this->valuation($json);
            if ($value) {
                $sources = $p->fresh()->sources ?? [];
                $sources['loom_valuation'] = $value + ['at' => now()->toDateString()];
                $p->forceFill(['sources' => $sources])->save();
            }
            Lookup::create($log + ['query' => mb_substr('property '.($p->sg_code ?: $v['address']), 0, 255), 'status' => 'ok']);
            $c->mark('ok', 'Last lookup '.now()->format('j M H:i'));

            return ['ok' => true, 'added' => $added, 'valuation' => $value,
                'message' => trim(($added ? $added.' transfer(s) added from LOOM. ' : 'No new transfers. ').($value ? 'LOOM estimate: R '.number_format($value['value'], 0, '.', ' ').'.' : ''))];
        } catch (\Throwable $e) {
            Lookup::create($log + ['query' => 'error', 'status' => 'error']);
            $c->mark('error', $e->getMessage());

            return ['ok' => false, 'message' => 'LOOM did not answer: '.mb_substr($e->getMessage(), 0, 200)];
        }
    }

    /** LOOM's own property report (a link or a PDF) for a property, when a report path is configured. */
    public function report(Property $p): array
    {
        $c = self::connector();
        $path = self::path($c->cred('report_path'), $this->values($p));
        abort_unless($c->ready() && $path, 422, 'Add LOOM’s property report path under Insights → Data Sources → LOOM.');
        $res = $this->http($c)->withHeaders(['Accept' => 'application/pdf, application/json'])->get($path);
        abort_unless($res->successful(), 422, 'LOOM could not produce the report (HTTP '.$res->status().').');
        if (str_contains((string) $res->header('Content-Type'), 'pdf')) {
            return ['pdf' => $res->body()];
        }
        $url = $this->pick((array) $res->json(), ['url', 'reportUrl', 'report_url', 'link', 'shareUrl', 'downloadUrl']);
        abort_unless($url, 422, 'LOOM answered without a report link.');

        return ['url' => $url];
    }

    /** LOOM's area / suburb insights (raw), shown beside our own figures. */
    public function area(string $suburb, ?string $town = null): ?array
    {
        $c = self::connector();
        $path = self::path($c->cred('area_path'), ['suburb' => $suburb, 'town' => $town]);
        if (! $c->ready() || ! $path) {
            return null;
        }

        return Cache::remember('loom-area:'.md5($path), now()->addHours(12), fn () => rescue(fn () => $this->http($c)->get($path)->throw()->json(), null, report: false));
    }

    /** Admin API explorer: GET any path and see the raw answer (for mapping LOOM's data models). */
    public function explore(string $path): array
    {
        $c = self::connector();
        abort_unless($c->ready(), 422, 'Switch LOOM on with its sign-in details first.');
        $res = $this->http($c)->get('/'.ltrim($path, '/'));
        $body = $res->json() ?? mb_substr($res->body(), 0, 4000);
        Lookup::create(['connector' => 'loom', 'query' => mb_substr('explore '.$path, 0, 255), 'status' => $res->successful() ? 'ok' : 'error', 'cost' => 0, 'created_at' => now(),
            'user_id' => auth()->id()]);

        return ['status' => $res->status(), 'content_type' => $res->header('Content-Type'), 'body' => $body,
            'fields' => is_array($body) ? array_slice(array_keys(Arr::dot($body)), 0, 200) : []];
    }

    // ---- reading answers -------------------------------------------------------------------------------------

    private function remember(Property $p, ?string $id, ?string $sg): void
    {
        $sources = $p->sources ?? [];
        if ($id) {
            $sources['loom_id'] = $id;
        }
        if ($sg && ! $p->sg_code) {
            $p->sg_code = preg_replace('/\s+/', '', $sg);
        }
        $p->sources = $sources;
        $p->save();
    }

    /** Best search result: same SG code / erf / unit, else the first. */
    private function bestMatch(array $found, Property $p): ?array
    {
        $list = array_is_list($found) ? $found : (collect(['results', 'items', 'data', 'properties', 'value', 'matches'])->map(fn ($k) => $found[$k] ?? null)->first(fn ($v) => is_array($v)) ?? [$found]);
        $list = array_values(array_filter($list, 'is_array'));
        foreach ($list as $r) {
            $sg = $this->pick($r, ['sgCode', 'sg_code', 'sg21', 'lpi']);
            $erf = $this->pick($r, ['erf', 'erfNumber', 'erf_no', 'standNumber']);
            $unit = $this->pick($r, ['unit', 'section', 'sectionNumber', 'unitNumber']);
            if (($p->sg_code && $sg && preg_replace('/\s+/', '', $sg) === $p->sg_code)
                || ($p->erf && $erf && (string) $erf === (string) $p->erf && (! $p->unit || (string) $unit === (string) $p->unit))) {
                return $r;
            }
        }

        return $list[0] ?? null;
    }

    /** LOOM's value estimate (and range) wherever it sits in the answer. */
    private function valuation(array $json): ?array
    {
        $flat = array_change_key_case(Arr::dot($json), CASE_LOWER);
        $find = function (array $names, float $min = 1000) use ($flat) {
            foreach ($flat as $k => $v) {
                $leaf = str_contains($k, '.') ? substr($k, strrpos($k, '.') + 1) : $k;
                if (in_array($leaf, $names, true) && is_numeric($v) && $v >= $min) {
                    return (float) $v;
                }
            }

            return null;
        };
        $value = $find(['estimatedvalue', 'estimated_value', 'valuation', 'avm', 'avmvalue', 'marketvalue', 'estimate', 'value_estimate', 'expectedvalue']);

        return $value ? ['value' => $value, 'low' => $find(['low', 'lowvalue', 'lowerbound', 'min', 'rangelow', 'valuelow']),
            'high' => $find(['high', 'highvalue', 'upperbound', 'max', 'rangehigh', 'valuehigh']),
            'confidence' => $find(['confidence', 'confidencescore', 'accuracy'], 0)] : null;
    }

    private function pick(array $row, array $names): ?string
    {
        foreach (array_change_key_case(Arr::dot($row), CASE_LOWER) as $k => $v) {
            $leaf = str_contains($k, '.') ? substr($k, strrpos($k, '.') + 1) : $k;
            if (in_array($leaf, array_map('strtolower', $names), true) && $v !== null && $v !== '' && ! is_array($v)) {
                return (string) $v;
            }
        }

        return null;
    }
}
