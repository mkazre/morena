<?php

namespace Tests\Feature;

use App\Models\Insights\Connector;
use App\Models\Insights\Lookup;
use App\Models\Insights\Property;
use App\Models\Insights\Transfer;
use App\Services\Insights\PropertyResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InsightsLoomTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
    }

    private function connect(array $creds): void
    {
        $this->actingAs($this->makeUser('admin'));
        $this->putJson('/api/v1/insights/sources/loom', ['enabled' => true, 'credentials' => $creds + [
            'base_url' => 'https://api.loom.test/v1',
            'search_path' => '/properties/search?address={address}&suburb={suburb}',
            'property_path' => '/properties/{sg_code}',
            'report_path' => '/reports/property/{sg_code}',
            'area_path' => '/areas/{suburb}/insights',
        ]])->assertOk();
    }

    public function test_loom_password_sign_in_finds_the_property_and_merges_deeds_and_valuation(): void
    {
        Http::fake([
            'login.loom.test/*' => Http::response(['access_token' => 'tok-123', 'expires_in' => 3600]),
            'api.loom.test/v1/properties/search*' => Http::response(['results' => [
                ['propertyId' => 'L-9', 'sgCode' => 'T0JR00000000012300000', 'erfNumber' => '123', 'address' => '10 Oak Street'],
            ]]),
            'api.loom.test/v1/properties/T0JR00000000012300000' => Http::response(['property' => [
                'sgCode' => 'T0JR00000000012300000', 'extent' => 1000,
                'transfers' => [
                    ['registrationDate' => '2014-03-12', 'purchasePrice' => 1450000, 'titleDeed' => 'T1111/2014', 'buyerType' => 'Private Person'],
                    ['registrationDate' => '2021-07-01', 'purchasePrice' => 1980000, 'titleDeed' => 'T2222/2021', 'buyerType' => 'Trust'],
                ],
                'valuation' => ['estimatedValue' => 2250000, 'low' => 2050000, 'high' => 2450000, 'confidence' => 78],
            ]]),
            'api.loom.test/v1/reports/property/*' => Http::response('%PDF-1.4 loom', 200, ['Content-Type' => 'application/pdf']),
            'api.loom.test/v1/areas/*' => Http::response(['medianPrice' => 1950000, 'salesLast12Months' => 42, 'averageDaysOnMarket' => 63]),
        ]);
        $this->connect(['auth_mode' => 'password', 'username' => 'agent@morena.test', 'password' => 'secret', 'client_id' => 'cid',
            'token_url' => 'https://login.loom.test/oauth2/v2.0/token', 'subscription_key' => 'sub-key']);

        $loom = Connector::for('loom');
        $this->assertTrue($loom->ready());
        $this->postJson('/api/v1/insights/sources/loom/test')->assertOk()->assertJsonPath('ok', true);

        $p = app(PropertyResolver::class)->resolve(['address' => '10 Oak Street', 'suburb' => 'Garsfontein'], 'test');
        $res = $this->postJson('/api/v1/insights/properties/'.$p->id.'/loom')->assertOk()->json();
        $this->assertTrue($res['ok']);
        $this->assertSame(2, $res['added']);
        $p->refresh();
        $this->assertSame('T0JR00000000012300000', $p->sg_code);
        $this->assertSame(1000, $p->land_m2);
        $this->assertEquals(1980000, $p->last_sale_price);
        $this->assertSame('trust', Transfer::where('source_ref', 'T2222/2021')->value('buyer_type'));
        $this->assertEquals(2250000, $p->sources['loom_valuation']['value']);
        $this->assertEquals(78, $p->sources['loom_valuation']['confidence']);

        // Signed in with the B2C password flow + the API Management key header.
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'login.loom.test') && $r['grant_type'] === 'password' && $r['username'] === 'agent@morena.test');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'api.loom.test') && $r->hasHeader('Authorization', 'Bearer tok-123') && $r->hasHeader('Ocp-Apim-Subscription-Key', 'sub-key'));

        // Again → no duplicates; the property page shows LOOM; the "Pull deeds" route uses LOOM too.
        $this->postJson('/api/v1/insights/properties/'.$p->id.'/loom')->assertOk()->assertJsonPath('added', 0);
        $this->assertSame(2, Transfer::where('source', 'loom')->count());
        $this->getJson('/api/v1/insights/properties/'.$p->id)->assertOk()->assertJsonPath('loom.on', true)->assertJsonPath('loom.report', true)
            ->assertJsonPath('loom.valuation.value', 2250000);
        $this->postJson('/api/v1/insights/properties/'.$p->id.'/deeds')->assertOk()->assertJsonPath('ok', true);

        // LOOM's own report (PDF), area insights and the explorer.
        $pdf = $this->get('/api/v1/insights/properties/'.$p->id.'/loom-report')->assertOk();
        $this->assertStringContainsString('application/pdf', $pdf->headers->get('Content-Type'));
        $this->getJson('/api/v1/insights/area?suburb=Garsfontein')->assertOk()->assertJsonPath('loom.0.label', 'Median price');
        $this->postJson('/api/v1/insights/sources/loom/explore', ['path' => '/areas/Garsfontein/insights'])->assertOk()->assertJsonPath('status', 200)
            ->assertJsonPath('body.salesLast12Months', 42);
        $this->postJson('/api/v1/insights/sources/loom/explore', ['path' => 'https://evil.test/x'])->assertStatus(422);
        $this->assertGreaterThanOrEqual(3, Lookup::where('connector', 'loom')->count());

        // Secrets stored encrypted and never sent back.
        $this->assertStringNotContainsString('secret', (string) \DB::table('ins_connectors')->where('key', 'loom')->value('credentials'));
        $fields = collect($this->getJson('/api/v1/insights/sources')->json('connectors'))->firstWhere('key', 'loom')['fields'];
        $this->assertNull(collect($fields)->firstWhere('name', 'password')['value']);
    }

    public function test_loom_key_mode_and_failures(): void
    {
        Http::fake([
            'api.loom.test/v1/properties/search*' => Http::response(['results' => []]),
            'api.loom.test/*' => Http::response(['message' => 'Unauthorized'], 401),
        ]);
        // Missing the key for "key" mode → not ready.
        $this->connect(['auth_mode' => 'key']);
        $this->assertFalse(Connector::for('loom')->ready());
        $this->putJson('/api/v1/insights/sources/loom', ['credentials' => ['subscription_key' => 'k-1']])->assertOk()->assertJsonPath('ready', true);

        $p = app(PropertyResolver::class)->resolve(['address' => '1 Nowhere Road', 'suburb' => 'Garsfontein'], 'test');
        $this->postJson('/api/v1/insights/properties/'.$p->id.'/loom')->assertOk()->assertJsonPath('ok', false);
        $this->assertSame(0, Transfer::count());
        Http::assertSent(fn (Request $r) => $r->hasHeader('Ocp-Apim-Subscription-Key', 'k-1') && ! $r->hasHeader('Authorization'));

        // Agents can pull LOOM data but can't see or change the keys.
        $this->actingAs($this->makeAgent()->user);
        $this->getJson('/api/v1/insights/sources')->assertForbidden();
        $this->postJson('/api/v1/insights/sources/loom/explore', ['path' => '/x'])->assertForbidden();
        $this->postJson('/api/v1/insights/properties/'.$p->id.'/loom')->assertOk();
    }
}
