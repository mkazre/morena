<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Insights\Connector;
use App\Models\Insights\Lookup;
use App\Models\Insights\Property;
use App\Models\Insights\Transfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** AfriGIS: OAuth2 + API key sign-in, address search, Deeds Office ownership, area trends, SG diagrams, owner search. */
class InsightsAfrigisTest extends TestCase
{
    use RefreshDatabase;

    private const SEOID = 'seo-12-kloof';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
    }

    /** Answers shaped exactly like AfriGIS's (taken from its OpenAPI specs and a live trial call; names invented). */
    private function fakeAfrigis(array $extra = []): void
    {
        $place = ['place_id' => self::SEOID, 'seoid' => self::SEOID, 'formatted_address' => '12 Kloof Street, Gardens, Cape Town, Western Cape, 8001',
            'location' => ['lat' => -33.927555, 'lng' => 18.412819], 'types' => ['street_address_level_1', 'street_address'], 'country' => 'South Africa'];
        $year = fn (int $y, int $median, float $growth, int $n) => ['registration_year' => $y, 'median' => $median, 'median_growth_percent' => $growth,
            'percentile_25' => (int) ($median * 0.7), 'percentile_75' => (int) ($median * 2), 'avg' => $median * 1.8, 'lowest_sale' => 50000, 'highest_sale' => 63000000,
            'total_sales' => $median * $n, 'total_properties_sold' => $n];
        Http::fake($extra + [
            'auth.afrigis.services/oauth2/token' => Http::response(['access_token' => 'ag-token', 'expires_in' => 3600, 'token_type' => 'Bearer']),
            'afrigis.services/geocode/api/v4/address*' => Http::response(['number_of_records' => 1, 'result' => [$place], 'code' => 200, 'message' => 'OK']),
            'afrigis.services/places-autocomplete/api/v3/autocomplete*' => Http::response(['result' => [
                ['seoid' => self::SEOID, 'description' => '12 Kloof Street, Gardens, Cape Town, Western Cape, 8001', 'title' => '12 Kloof Street', 'types' => ['street_address']],
            ], 'code' => 200]),
            'afrigis.services/places-details/api/v4/details*' => Http::response(['result' => $place + ['address_components' => [
                ['long_name' => '12', 'types' => ['street_number']], ['long_name' => 'Kloof Street', 'types' => ['route']],
                ['long_name' => 'Gardens', 'types' => ['sublocality_level_1', 'sublocality', 'political']], ['long_name' => 'Cape Town', 'types' => ['locality', 'political']],
                ['long_name' => 'City of Cape Town Metropolitan Municipality', 'types' => ['administrative_area_level_3', 'political']],
                ['long_name' => 'Western Cape', 'types' => ['administrative_area_level_1', 'political']], ['long_name' => '8001', 'types' => ['postal_code']],
            ]], 'code' => 200]),
            'afrigis.services/srw-reversegeocode-sq/*' => Http::response(['result' => [$place], 'code' => 200]),
            'afrigis.services/property-search/v3/ownership/*' => Http::response(['result' => ['properties' => [[
                'deeds_office' => 'CAPE TOWN', 'type' => 'Erf', 'township' => 'CAPE TOWN', 'registration_div' => 'CAPE', 'erf' => 96214, 'portion' => 0, 'scheme' => null,
                'extent' => 1773.0, 'lpicode' => 'C01600070009621400000', 'cadastral_reference' => ['abc'],
                'latest_transfer_details' => ['buyers' => [['id' => '202130099707', 'marital_status' => null, 'name' => 'KLOOF HOLDINGS PTY LTD', 'share_perc' => null, 'type' => 'Company']],
                    'purchased_date' => '2023-02-24', 'purchased_price' => 4650000, 'registration_date' => '2023-11-24', 'title_deed' => 'T50392/2023'],
                'address' => ['seoid' => 'parcel-seo', 'formatted_address' => 'Erf 96214 Gardens, Cape Town'],
            ]]], 'code' => 200, 'message' => 'OK']),
            'afrigis.services/property-search/v3/person*' => Http::response(['result' => ['name' => 'JANE TEST', 'id' => '8001015009087', 'type' => 'Private Person',
                'marital_status' => 'Married', 'property' => [['type' => 'Sectional', 'township' => 'SEA POINT', 'scheme' => ['name' => 'OCEAN VIEW', 'number' => 12, 'year' => 1985, 'unit' => 4],
                    'extent' => 82, 'lpicode' => 'C01600000000000000001', 'transfer' => ['title_deed' => 'ST100/2019', 'purchased_date' => '2019-01-10', 'registration_date' => '2019-04-01',
                        'purchased_price' => 2100000, 'share_perc' => 50]]]], 'code' => 200]),
            'afrigis.services/property-analysis/v1/sales/*' => Http::response(['result' => [
                'property_details' => ['address' => ['seoid' => 'gardens', 'formatted_address' => 'Gardens, Cape Town, Western Cape']],
                'sales_trend' => [$year(2016, 2000000, 5.0, 300), $year(2024, 2900000, 4.0, 260), $year(2025, 3120000, 7.59, 250), $year(2026, 3135000, 0.48, 242)],
                'updated_at' => 'JUL 2026']]),
            'afrigis.services/property-analysis/v1/bonds/*' => Http::response(['result' => ['bonds_trend' => [
                ['registration_year' => 2026, 'median' => 2300000, 'total_registered_bonds' => 205, 'total_bond' => 1096959489],
            ], 'updated_at' => 'JUL 2026']]),
            'afrigis.services/property-diagrams/v1/data/by-*' => Http::response(['code' => 200, 'result' => ['documents' => [['documentNumber' => 'A9383/1990', 'pageNumber' => '1', 'id' => 'doc%2B1']],
                'zipFileDownloadId' => 'zip%2B1'], 'message' => '200 OK']),
            'afrigis.services/property-diagrams/v1/data/download-thumbnail*' => Http::response('PNGDATA', 200, ['Content-Type' => 'image/png']),
        ]);
    }

    private function connect(): void
    {
        $this->actingAs($this->makeUser('admin'));
        $this->putJson('/api/v1/insights/sources/afrigis', ['enabled' => true, 'credentials' => ['client_id' => 'cid', 'client_secret' => 'csecret', 'api_key' => 'akey']])
            ->assertOk()->assertJsonPath('ready', true);
    }

    public function test_connect_and_test_signs_in_with_basic_auth_and_sends_the_api_key(): void
    {
        $this->fakeAfrigis();
        $this->connect();
        $this->assertStringNotContainsString('csecret', (string) \DB::table('ins_connectors')->where('key', 'afrigis')->value('credentials'));

        $this->postJson('/api/v1/insights/sources/afrigis/test')->assertOk()->assertJsonPath('ok', true);

        Http::assertSent(fn (Request $r) => $r->url() === 'https://auth.afrigis.services/oauth2/token'
            && $r->hasHeader('Authorization', 'Basic '.base64_encode('cid:csecret')) && $r['grant_type'] === 'client_credentials');
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://afrigis.services/geocode/api/v4/address')
            && $r->hasHeader('Authorization', 'Bearer ag-token') && $r->hasHeader('x-api-key', 'akey'));
    }

    public function test_a_product_missing_from_the_subscription_explains_itself(): void
    {
        $this->fakeAfrigis(['afrigis.services/geocode/*' => Http::response(['message' => 'Forbidden'], 403)]);
        $this->connect();

        $this->postJson('/api/v1/insights/sources/afrigis/test')->assertOk()->assertJsonPath('ok', false)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'isn’t switched on for your API key'));
    }

    public function test_address_search_lookup_deeds_trends_and_diagrams(): void
    {
        $this->fakeAfrigis();
        $this->connect();
        $this->actingAs($agent = $this->makeUser('agent'));

        // Suggestions while typing come from AfriGIS, with their id.
        $s = $this->getJson('/api/v1/insights/search?q=12 Kloof Street')->assertOk()->json('addresses');
        $this->assertSame(self::SEOID, $s[0]['seoid']);
        $this->assertSame('Gardens', $s[0]['suburb']);

        // Picking one makes the property from AfriGIS's exact address and remembers the id.
        $id = $this->postJson('/api/v1/insights/locate', ['address' => $s[0]['label'], 'seoid' => self::SEOID])->assertOk()->json('id');
        $p = Property::find($id);
        $this->assertSame('12 Kloof Street', $p->address);
        $this->assertSame('Gardens', $p->suburb);
        $this->assertSame('afrigis', $p->geo_source);
        $this->assertSame(self::SEOID, $p->sources['afrigis_seoid']);

        // The property page carries the suburb's Deeds Office sales and bond figures.
        $x = $this->getJson('/api/v1/insights/properties/'.$id)->assertOk()->json('afrigis');
        $this->assertTrue($x['on']);
        $this->assertSame('Gardens, Cape Town, Western Cape', $x['trends']['area']);
        $last = collect($x['trends']['years'])->last();
        $this->assertSame([2026, 242, 3135000, 205], [$last['year'], $last['sales'], $last['median'], $last['bonds']]);

        // Deeds lookup: SG code, erf, extent, owner type, the transfer — owners kept for the page, the ID number not kept.
        $this->postJson('/api/v1/insights/properties/'.$id.'/afrigis')->assertOk()->assertJsonPath('ok', true)->assertJsonPath('added', 1);
        $p->refresh();
        $this->assertSame('C01600070009621400000', $p->sg_code);
        $this->assertSame('96214', $p->erf);
        $this->assertSame(1773, $p->land_m2);
        $this->assertSame('company', $p->owner_type);
        $this->assertSame('T50392/2023', $p->sources['afrigis']['title_deed']);
        $this->assertSame('KLOOF HOLDINGS PTY LTD', $p->sources['afrigis']['owners'][0]['name']);
        $this->assertStringNotContainsString('202130099707', json_encode($p->sources));
        $t = Transfer::where('source', 'afrigis')->sole();
        $this->assertEquals(4650000, $t->price);
        $this->assertSame('2023-02-24', $t->sale_date->toDateString());
        $this->assertSame('2023-11-24', $t->registration_date->toDateString());
        $this->assertEquals(4650000, $p->last_sale_price);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/property-search/v3/ownership/address?reference='.self::SEOID));

        // Pulling again doesn't duplicate the transfer.
        $this->postJson('/api/v1/insights/properties/'.$id.'/afrigis')->assertOk()->assertJsonPath('added', 0);
        $this->assertSame(1, Transfer::where('source', 'afrigis')->count());

        // SG diagrams: listed, and each file passes through.
        $d = $this->getJson('/api/v1/insights/properties/'.$id.'/diagrams')->assertOk()->json();
        $this->assertSame('A9383/1990', $d['documents'][0]['number']);
        $this->get('/api/v1/insights/diagram?kind=thumbnail&id='.urlencode($d['documents'][0]['id']))->assertOk()->assertHeader('Content-Type', 'image/png');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'download-thumbnail?documentId=doc%2B1'));

        // Every paid call is logged.
        $this->assertGreaterThanOrEqual(3, Lookup::where('connector', 'afrigis')->where('status', 'ok')->count());
    }

    public function test_a_spent_quota_keeps_the_page_working_and_is_not_asked_again_on_every_view(): void
    {
        $this->fakeAfrigis(['afrigis.services/property-analysis/*' => Http::response(['message' => 'Limit Exceeded'], 429)]);
        $this->connect();
        $this->actingAs($this->makeUser('agent'));
        $id = $this->postJson('/api/v1/insights/locate', ['address' => '12 Kloof Street', 'seoid' => self::SEOID])->assertOk()->json('id');

        $this->getJson('/api/v1/insights/properties/'.$id)->assertOk()->assertJsonPath('afrigis.on', true)->assertJsonPath('afrigis.trends', null);
        $this->getJson('/api/v1/insights/properties/'.$id)->assertOk();
        // One call (no retries on a spent quota), and none on the second view.
        $this->assertSame(1, collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'property-analysis'))->count());
        $this->assertStringContainsString('usage limit', Connector::for('afrigis')->last_message);
    }

    public function test_area_page_and_map_click_use_afrigis(): void
    {
        $this->fakeAfrigis();
        $this->connect();
        $this->actingAs($this->makeUser('agent'));

        $a = $this->getJson('/api/v1/insights/area?suburb=Gardens')->assertOk()->json('afrigis');
        $this->assertTrue($a['on']);
        $this->assertSame(250, $a['trends']['years'][2]['sales']);

        // A click on the map gets its street address from AfriGIS's reverse geocoding.
        $id = $this->postJson('/api/v1/insights/locate', ['lat' => -33.9275, 'lng' => 18.4128])->assertOk()->json('id');
        $this->assertSame('12 Kloof Street', Property::find($id)->address);
    }

    public function test_owner_search_needs_a_reason_is_audited_and_not_stored(): void
    {
        $this->fakeAfrigis();
        $this->connect();
        $this->actingAs($this->makeUser('agent'));

        $this->postJson('/api/v1/insights/owner-search', ['id_number' => '123'])->assertUnprocessable()->assertJsonValidationErrors(['id_number', 'reason']);
        $r = $this->postJson('/api/v1/insights/owner-search', ['id_number' => '8001015009087', 'reason' => 'FICA for the seller of Ocean View 4'])->assertOk()->json();
        $this->assertSame('JANE TEST', $r['name']);
        $this->assertSame('ST100/2019', $r['properties'][0]['title_deed']);
        $this->assertEquals(50, $r['properties'][0]['share']);
        $this->assertStringContainsString('800101*******', AuditLog::where('event', 'insights')->sole()->label);
        $this->assertSame('person 800101*******', Lookup::where('connector', 'afrigis')->latest('id')->first()->query);
        $this->assertSame(0, Property::count()); // nothing about the person is saved

        // HR / finance staff can't search people.
        $this->actingAs($this->makeUser('hr'));
        $this->postJson('/api/v1/insights/owner-search', ['id_number' => '8001015009087', 'reason' => 'curious'])->assertForbidden();
    }

    public function test_switched_off_afrigis_falls_back_to_openstreetmap(): void
    {
        Http::fake(['nominatim.openstreetmap.org/*' => Http::response([['lat' => '-25.79', 'lon' => '28.29', 'display_name' => '14 Oak Street, Garsfontein',
            'address' => ['house_number' => '14', 'road' => 'Oak Street', 'suburb' => 'Garsfontein', 'city' => 'Pretoria']]])]);
        $this->actingAs($this->makeUser('agent'));
        Connector::for('afrigis');

        $id = $this->postJson('/api/v1/insights/locate', ['address' => '14 Oak Street, Garsfontein'])->assertOk()->json('id');
        $this->assertSame('osm', Property::find($id)->geo_source);
        $this->getJson('/api/v1/insights/properties/'.$id)->assertOk()->assertJsonPath('afrigis.on', false);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'afrigis'));
    }
}
