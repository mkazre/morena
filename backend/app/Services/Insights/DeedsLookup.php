<?php

namespace App\Services\Insights;

use App\Models\Insights\Connector;
use App\Models\Insights\Lookup;
use App\Models\Insights\Property;
use App\Models\Insights\Transfer;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Paid deeds / property data. LOOM and AfriGIS have their own classes (Loom, Afrigis) that know their APIs; for the
 * others (Lexis WinDeed, Lightstone, Searchworks) each provider gives its exact endpoint
 * when the account is opened, so an admin pastes the credentials and the lookup URL from the provider's API docs; this
 * class signs the request the provider's way (OAuth client credentials, basic auth or API key), and maps the answer
 * — whatever the provider calls its fields — into transfers on the property. Every lookup is logged for billing.
 */
class DeedsLookup
{
    public const PROVIDERS = ['loom', 'afrigis', 'windeed', 'lightstone', 'searchworks'];

    public function __construct(private CrmSync $sync) {}

    /** First provider that is switched on with all its keys. */
    public function provider(): ?Connector
    {
        foreach (self::PROVIDERS as $key) {
            $c = Connector::for($key);
            if ($c->ready()) {
                return $c;
            }
        }

        return null;
    }

    /** Fetch deeds history for a property and merge it in. Returns the number of transfers added. */
    public function enrich(Property $p, ?User $by = null): array
    {
        $c = $this->provider();
        if (! $c) {
            return ['ok' => false, 'message' => 'No deeds data provider is switched on yet. Add one under Insights → Data Sources.'];
        }
        if ($c->key === 'loom') {
            return app(Loom::class)->enrich($p, $by);
        }
        if ($c->key === 'afrigis') {
            return app(Afrigis::class)->enrich($p, $by);
        }
        $url = strtr((string) $c->cred('lookup_url'), array_map(fn ($v) => rawurlencode((string) $v), [
            '{address}' => $p->address ?: trim($p->street_number.' '.$p->street.', '.$p->suburb), '{erf}' => $p->erf, '{township}' => $p->township ?: $p->suburb,
            '{sg_code}' => $p->sg_code, '{scheme}' => $p->scheme?->name, '{unit}' => $p->unit,
        ]));
        $log = ['connector' => $c->key, 'query' => mb_substr($url, 0, 255), 'property_id' => $p->id, 'user_id' => $by?->id, 'created_at' => now(),
            'cost' => (float) config('insights.connectors.'.$c->key.'.cost', 0)];
        try {
            $json = $this->request($c)->get($url)->throw()->json();
        } catch (\Throwable $e) {
            Lookup::create($log + ['status' => 'error']);
            $c->mark('error', $e->getMessage());

            return ['ok' => false, 'message' => 'The provider did not answer: '.mb_substr($e->getMessage(), 0, 200)];
        }
        $added = $this->merge($p, (array) $json, $c->key);
        Lookup::create($log + ['status' => 'ok']);
        $c->mark('ok', 'Last lookup '.now()->format('j M H:i'));

        return ['ok' => true, 'added' => $added, 'message' => $added ? $added.' transfer(s) added from '.config('insights.connectors.'.$c->key.'.name') : 'No new transfers found.'];
    }

    /** Test the keys without spending a lookup where the provider allows (token fetch / bare request). */
    public function test(Connector $c): array
    {
        if ($c->key === 'afrigis') {
            return app(Afrigis::class)->test();
        }
        try {
            $auth = config('insights.connectors.'.$c->key.'.auth');
            if ($auth === 'oauth') {
                $this->token($c, fresh: true);

                return ['ok' => true, 'message' => 'Signed in to '.config('insights.connectors.'.$c->key.'.name').' successfully.'];
            }
            $base = parse_url((string) $c->cred('lookup_url'));
            $root = ($base['scheme'] ?? 'https').'://'.($base['host'] ?? '');
            $status = $this->request($c)->get($root)->status();

            return ['ok' => $status < 500 && $status !== 401 && $status !== 403, 'message' => 'The provider answered with HTTP '.$status.($status === 401 || $status === 403 ? ' — the keys were refused.' : '.')];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => mb_substr($e->getMessage(), 0, 300)];
        }
    }

    private function request(Connector $c)
    {
        $http = Http::timeout(30)->acceptJson()->withHeaders(['User-Agent' => config('insights.user_agent')]);

        return match (config('insights.connectors.'.$c->key.'.auth')) {
            'oauth' => $http->withToken($this->token($c)),
            'basic' => $http->withBasicAuth((string) $c->cred('username'), (string) $c->cred('password')),
            default => $http->withHeaders(['x-api-key' => (string) $c->cred('api_key'), 'Authorization' => 'Bearer '.$c->cred('api_key')]),
        };
    }

    private function token(Connector $c, bool $fresh = false): string
    {
        $key = 'insights-token:'.$c->key.':'.md5((string) $c->cred('client_id'));
        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, now()->addMinutes(50), fn () => Http::asForm()->timeout(20)->post((string) $c->cred('token_url'), [
            'grant_type' => 'client_credentials', 'client_id' => $c->cred('client_id'), 'client_secret' => $c->cred('client_secret'),
        ])->throw()->json('access_token') ?? throw new \RuntimeException('No access token in the provider\'s answer.'));
    }

    /**
     * Find transfer-like records anywhere in the answer (arrays of objects with a date and a price) and store them.
     * Field names vary per provider, so several common spellings are recognised.
     */
    public function merge(Property $p, array $json, string $source): int
    {
        $records = [];
        $walk = function ($node) use (&$walk, &$records) {
            if (! is_array($node)) {
                return;
            }
            if (Arr::isAssoc($node)) {
                $flat = array_change_key_case(Arr::dot($node), CASE_LOWER);
                $date = $this->first($flat, ['registrationdate', 'registration_date', 'transferdate', 'transfer_date', 'regdate', 'date_registered', 'purchasedate', 'purchase_date', 'saledate', 'sale_date']);
                $price = $this->first($flat, ['purchaseprice', 'purchase_price', 'price', 'saleprice', 'sale_price', 'amount', 'consideration']);
                if ($date && $price) {
                    $records[] = ['date' => $date, 'price' => $price, 'flat' => $flat];
                }
            }
            foreach ($node as $child) {
                $walk($child);
            }
        };
        $walk($json);

        $added = 0;
        foreach ($records as $r) {
            $price = Importers::money((string) $r['price']);
            $ts = strtotime((string) $r['date']);
            if (! $price || ! $ts) {
                continue;
            }
            $date = date('Y-m-d', $ts);
            $ref = $this->first($r['flat'], ['titledeed', 'title_deed', 'titledeednumber', 'deed_number', 'deednumber', 'documentnumber']) ?? ($p->id.':'.$date.':'.$price);
            $t = Transfer::firstOrCreate(['source' => $source, 'source_ref' => mb_substr((string) $ref, 0, 80)], [
                'property_id' => $p->id, 'sale_date' => $date, 'registration_date' => $date, 'price' => $price,
                'buyer_type' => $this->ownerType($this->first($r['flat'], ['buyertype', 'buyer_type', 'ownertype', 'owner_type', 'persontype'])),
                'bond_amount' => Importers::money((string) $this->first($r['flat'], ['bondamount', 'bond_amount', 'bond.amount'])),
                'bond_bank' => $this->first($r['flat'], ['bondholder', 'bond_holder', 'bank', 'bond.institution']), 'confidence' => 98,
            ]);
            $t->wasRecentlyCreated && $added++;
        }
        foreach (['sg_code' => ['sgcode', 'sg_code', 'sg21', 'lpi'], 'land_m2' => ['extent', 'erfsize', 'erf_size', 'size'], 'township' => ['township', 'townshipname']] as $field => $names) {
            $flat = array_change_key_case(Arr::dot($json), CASE_LOWER);
            $v = $this->first($flat, $names);
            if ($v && ! $p->{$field}) {
                $p->{$field} = $field === 'land_m2' ? (int) Importers::money((string) $v) : (string) $v;
            }
        }
        $p->save();
        if ($added) {
            $this->sync->refreshLastSale($p);
        }

        return $added;
    }

    private function first(array $flat, array $names): ?string
    {
        foreach ($flat as $k => $v) {
            $leaf = str_contains($k, '.') ? substr($k, strrpos($k, '.') + 1) : $k;
            if ((in_array($leaf, $names, true) || in_array($k, $names, true)) && $v !== null && $v !== '' && ! is_array($v)) {
                return (string) $v;
            }
        }

        return null;
    }

    private function ownerType(?string $v): ?string
    {
        $v = mb_strtolower((string) $v);

        return match (true) {
            $v === '' => null,
            str_contains($v, 'trust') => 'trust',
            str_contains($v, 'company') || str_contains($v, 'pty') || str_contains($v, 'cc') || str_contains($v, 'juristic') => 'company',
            str_contains($v, 'state') || str_contains($v, 'municipal') => 'state',
            default => 'natural',
        };
    }
}
