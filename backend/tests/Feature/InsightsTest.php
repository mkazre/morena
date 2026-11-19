<?php

namespace Tests\Feature;

use App\Models\Deal;
use App\Models\Insights\Area;
use App\Models\Insights\Connector;
use App\Models\Insights\Crime;
use App\Models\Insights\MarketListing;
use App\Models\Insights\Property;
use App\Models\Insights\Report;
use App\Models\Insights\School;
use App\Models\Insights\Transfer;
use App\Models\Insights\Valuation;
use App\Models\Lead;
use App\Models\Listing;
use App\Models\PipelineStage;
use App\Services\Insights\Importers;
use App\Services\Insights\Market;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class InsightsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        Http::fake([
            'nominatim.openstreetmap.org/*' => Http::response([['lat' => '-25.7900', 'lon' => '28.2900', 'display_name' => '14 Oak Street, Garsfontein, Pretoria',
                'address' => ['house_number' => '14', 'road' => 'Oak Street', 'suburb' => 'Garsfontein', 'city' => 'Pretoria', 'state' => 'Gauteng', 'postcode' => '0081']]]),
            'overpass-api.de/*' => Http::response(['elements' => [
                ['type' => 'node', 'id' => 1, 'lat' => -25.7905, 'lon' => 28.2905, 'tags' => ['shop' => 'supermarket', 'name' => 'Spar Garsfontein']],
                ['type' => 'node', 'id' => 2, 'lat' => -25.7920, 'lon' => 28.2880, 'tags' => ['amenity' => 'hospital', 'name' => 'Life Wilgers']],
            ]]),
            'custom.resbank.co.za/*' => Http::response([
                ['Name' => 'SARB Policy Rate', 'Date' => '2026-11-18', 'Value' => 7.25], ['Name' => 'Prime lending rate', 'Date' => '2026-11-18', 'Value' => 10.75],
            ]),
        ]);
    }

    /** A sold home in Garsfontein through the CRM (listing → closed deal). */
    private function sale(string $title, float $price, string $closed, array $listing = []): Deal
    {
        $agent = $this->agent ??= $this->makeAgent(name: 'Thabo Agent');
        $l = Listing::create($listing + ['title' => $title, 'address' => $title, 'suburb' => 'Garsfontein', 'price' => $price * 1.05, 'agent_id' => $agent->id,
            'beds' => 3, 'baths' => 2, 'property_type' => 'house', 'listed_at' => \Carbon\Carbon::parse($closed)->subDays(60), 'status' => 'sold']);

        return Deal::create(['property_title' => $title, 'listing_id' => $l->id, 'sale_value' => $price, 'status' => 'closed', 'closed_at' => $closed,
            'registration_date' => $closed, 'selling_agent_id' => $agent->id, 'listing_agent_id' => $agent->id, 'pipeline_stage_id' => PipelineStage::ordered()->first()->id]);
    }

    private ?\App\Models\Staff $agent = null;

    public function test_crm_sales_and_listings_feed_insights_and_power_stats_and_valuations(): void
    {
        $this->sale('10 Oak Street', 1_800_000, now()->subMonths(3)->toDateString(), ['lat' => -25.7901, 'lng' => 28.2901, 'floor_m2' => 180]);
        $this->sale('22 Oak Street', 2_000_000, now()->subMonths(8)->toDateString(), ['lat' => -25.7910, 'lng' => 28.2910, 'floor_m2' => 200]);
        $this->sale('5 Elm Road', 1_700_000, now()->subMonths(14)->toDateString(), ['lat' => -25.7930, 'lng' => 28.2930, 'floor_m2' => 170]);
        $this->sale('8 Elm Road', 2_100_000, now()->subMonths(20)->toDateString(), ['lat' => -25.7940, 'lng' => 28.2940, 'floor_m2' => 210]);

        $this->assertSame(4, Transfer::where('source', 'crm')->count());
        $this->assertSame(4, MarketListing::where('source', 'crm')->count());
        $p = Property::where('address', '10 Oak Street')->sole();
        $this->assertSame('Garsfontein', $p->suburb);
        $this->assertSame('Oak Street', $p->street);
        $this->assertEquals(1_800_000, $p->last_sale_price);
        $this->assertSame($p->id, Listing::where('title', '10 Oak Street')->value('insight_property_id'));

        // Re-saving doesn't duplicate; a reopened deal is withdrawn from the sales record.
        $deal = Deal::where('property_title', '5 Elm Road')->first();
        $deal->update(['status' => 'open']);
        $this->assertSame(3, Transfer::count());
        $deal->update(['status' => 'closed']);
        $this->assertSame(4, Transfer::count());

        $m = app(Market::class);
        $stats = $m->stats(['suburb' => 'garsfontein']);
        $this->assertSame(4, $stats['sales']);
        $this->assertEquals(1_900_000, $stats['median_price']);
        $this->assertNotNull($stats['median_per_m2']);
        $this->assertNotEmpty($stats['trend']);
        $this->assertSame(60.0, (float) $stats['median_days_on_market']);

        $v = $m->valuation(['lat' => -25.7905, 'lng' => 28.2905, 'suburb' => 'Garsfontein', 'property_type' => 'house', 'floor_m2' => 190]);
        $this->assertNotNull($v['estimate']);
        $this->assertGreaterThan(1_600_000, $v['estimate']);
        $this->assertLessThan(2_300_000, $v['estimate']);
        $this->assertLessThan($v['estimate'], $v['low']);
        $this->assertCount(4, $v['comparables']);

        $this->assertSame(53544.0 + (2_400_000 - 2_329_300) * 0.08, Market::transferDuty(2_400_000));
    }

    public function test_public_datasets_import(): void
    {
        $dir = sys_get_temp_dir();
        // Valuation roll (Tshwane-style headings, semicolon-separated, values with spaces).
        file_put_contents($roll = $dir.'/roll.csv', "Erf No;Township;Street Address;Market Value;Rating Category;Extent\n"
            ."123;Garsfontein;10 Oak Street;\"1 650 000\";Residential;1000\n456;Garsfontein;30 Pine Avenue;\"2 200 000\";Residential;1200\n;;;;;\n");
        $import = app(Importers::class)->run('valuation_roll', $roll, ['preset' => 'tshwane']);
        $this->assertSame('done', $import->status);
        $this->assertSame(2, $import->created + $import->updated);
        $this->assertEquals(1_650_000, Property::where('erf', '123')->value('municipal_value'));
        $this->assertSame(2, Valuation::count());
        // Matching: the roll line for 10 Oak Street merges into the CRM's property instead of creating a second one.
        $this->sale('10 Oak Street', 1_800_000, now()->subMonth()->toDateString());
        $this->assertSame(1, Property::where('street', 'Oak Street')->count());

        // SAPS crime (wide format: one column per financial year).
        file_put_contents($crime = $dir.'/crime.csv', "Station,Province,Crime Category,April 2023 to March 2024,April 2024 to March 2025\n"
            ."Garsfontein,Gauteng,Burglary at residential premises,420,380\nGarsfontein,Gauteng,Common assault,150,160\n");
        app(Importers::class)->run('crime', $crime);
        $this->assertSame(4, Crime::count());
        $safety = app(Market::class)->safety(null, null, 'Garsfontein');
        $this->assertSame(2025, $safety['latest_year']);
        $this->assertEquals(-5.3, $safety['change_percent']); // (540 - 570) / 570

        // DataFirst "SAPS Annual Crime Records" layout: one row per station per year, crime types as columns, with the station's position.
        file_put_contents($df = $dir.'/sapacr.csv', "year,station,loc_mn,dc_mn,longitude,latitude,murder,aggr_robbery,robbery_res,burglary_res,common_assault,sexual_offences,rape
"
            ."2023/2024,lyttelton,city of tshwane,city of tshwane,\"28,2100\",\"-25,8350\",10,200,40,500,150,30,20
"
            ."2024/2025,Lyttelton,City of Tshwane,City of Tshwane,28.2100,-25.8350,8,180,30,450,140,28,18
");
        app(Importers::class)->run('crime', $df);
        $this->assertSame(14, Crime::where('precinct', 'Lyttelton')->count());
        $this->assertSame('2024/2025', Crime::where('precinct', 'Lyttelton')->max('period'));
        $this->assertNotNull(Area::where('kind', 'precinct')->where('name', 'Lyttelton')->value('lat'));
        // A property 1.5km away uses its nearest station; subtotals aren't double-counted.
        $sf = app(Market::class)->safety(-25.8420, 28.2230, 'Centurion');
        $this->assertSame('Lyttelton', $sf['precinct']);
        $this->assertGreaterThan(0, $sf['station_km']);
        $this->assertSame(8 + 180 + 450 + 140 + 18, $sf['total']); // robbery_res (part of aggravated robbery) and the sexual-offences total left out
        $this->assertSame(480, collect($sf['groups'])->firstWhere('group', 'Crimes at homes')['count']); // house burglary + house robbery
        $this->assertSame(['2024/2025', 2025], Importers::financialYear('2024/25'));

        // DBE schools masterlist.
        file_put_contents($schools = $dir.'/schools.csv', "NatEMIS,Institution_Name,Sector,Phase_PED,Quintile,NoFeeSchool,GIS_Long,GIS_Lat,Town_City,Province\n"
            ."700400001,GARSFONTEIN PRIMARY SCHOOL,PUBLIC,PRIMARY SCHOOL,5,NO,28.2895,-25.7898,PRETORIA,GAUTENG\n");
        app(Importers::class)->run('schools', $schools);
        $this->assertSame('Garsfontein Primary School', School::sole()->name);

        // Suburb boundary (GeoJSON) — properties inside it get the area.
        file_put_contents($geo = $dir.'/suburbs.geojson', json_encode(['type' => 'FeatureCollection', 'features' => [[
            'type' => 'Feature', 'properties' => ['SP_NAME' => 'Garsfontein'],
            'geometry' => ['type' => 'Polygon', 'coordinates' => [[[28.28, -25.80], [28.30, -25.80], [28.30, -25.78], [28.28, -25.78], [28.28, -25.80]]]],
        ]]]));
        app(Importers::class)->run('boundaries', $geo, ['kind' => 'suburb']);
        $area = Area::where('kind', 'suburb')->sole();
        $this->assertTrue(\App\Services\Insights\Geo::inside(-25.79, 28.29, json_decode($area->geometry, true)));
        $this->assertFalse(\App\Services\Insights\Geo::inside(-25.70, 28.29, json_decode($area->geometry, true)));
    }

    public function test_staff_research_share_reports_and_admin_manage_sources(): void
    {
        Mail::fake();
        $this->sale('10 Oak Street', 1_800_000, now()->subMonths(3)->toDateString(), ['lat' => -25.7901, 'lng' => 28.2901]);
        $this->sale('22 Oak Street', 2_000_000, now()->subMonths(8)->toDateString(), ['lat' => -25.7910, 'lng' => 28.2910]);
        $this->sale('5 Elm Road', 1_700_000, now()->subMonths(14)->toDateString(), ['lat' => -25.7930, 'lng' => 28.2930]);
        $agentUser = $this->agent->user;
        $this->actingAs($agentUser);

        $this->getJson('/api/v1/insights')->assertOk()->assertJsonPath('counts.sales_12m', 2);
        $this->getJson('/api/v1/insights/search?q=Oak')->assertOk()->assertJsonCount(2, 'properties');

        // Look up a new address → geocoded (OSM, faked) and created.
        $id = $this->postJson('/api/v1/insights/locate', ['address' => '14 Oak Street, Garsfontein'])->assertOk()->json('id');
        $p = Property::find($id);
        $this->assertSame('Garsfontein', $p->suburb);
        $this->assertEquals(-25.79, $p->lat);

        $this->putJson('/api/v1/insights/properties/'.$id, ['beds' => 3, 'floor_m2' => 190, 'property_type' => 'house'])->assertOk();
        $data = $this->getJson('/api/v1/insights/properties/'.$id)->assertOk()->json();
        $this->assertNotNull($data['valuation']['estimate']);
        $this->assertSame(2, $data['amenities']['categories']['shop']['count'] + $data['amenities']['categories']['health']['count']);

        $this->getJson('/api/v1/insights/area?suburb=Garsfontein')->assertOk()->assertJsonPath('stats.sales', 3);
        $this->getJson('/api/v1/insights/market?suburb=Garsfontein&months=24')->assertOk()->assertJsonPath('share.sales.0.agency', 'You');
        $this->getJson('/api/v1/insights/map?bbox=28.2,-25.9,28.4,-25.7&layer=sales')->assertOk()->assertJsonCount(3, 'features');
        $this->getJson('/api/v1/insights/area')->assertStatus(422);

        // Save and share a valuation report; opening the link counts a view (not for previews).
        $rep = $this->postJson('/api/v1/insights/reports', ['type' => 'valuation', 'property_id' => $id, 'note' => 'Lovely home — let\'s chat.'])->assertOk()->json();
        $this->assertStringContainsString('/insights/r/', $rep['url']);
        $this->assertNotEmpty($rep['summary']);
        $this->app['auth']->forgetGuards();
        $token = Report::sole()->token;
        $this->get('/insights/r/'.$token)->assertOk()->assertSee('Estimated value')->assertSee('Lovely home')->assertSee('14 Oak Street');
        $this->get('/insights/r/'.$token.'?preview=1')->assertOk();
        $this->assertSame(1, Report::sole()->views);
        $this->get('/insights/r/'.str_repeat('x', 32))->assertNotFound();
        $this->postJson('/api/v1/insights/reports', ['type' => 'area', 'suburb' => 'Garsfontein'])->assertUnauthorized();

        // Area report + watch + prospects.
        $this->actingAs($agentUser);
        $this->postJson('/api/v1/insights/reports', ['type' => 'area', 'suburb' => 'Garsfontein'])->assertOk();
        $this->postJson('/api/v1/insights/watches', ['name' => 'My patch'])->assertStatus(422);
        $w = $this->postJson('/api/v1/insights/watches', ['name' => 'My patch', 'suburbs' => ['garsfontein']])->assertCreated()->json();
        $this->getJson('/api/v1/insights/watches')->assertOk()->assertJsonPath('data.0.changes.properties', 4);
        Property::where('address', '22 Oak Street')->update(['last_sale_date' => now()->subYears(9)]);
        $this->getJson('/api/v1/insights/prospects?watch='.$w['id'])->assertOk()->assertJsonPath('count', 1);
        $this->assertSame(1, app(\App\Services\Insights\Watches::class)->sendDue());

        // Data sources are admin-only.
        $this->getJson('/api/v1/insights/sources')->assertForbidden();
        $this->actingAs($this->makeUser('admin'));
        $src = collect($this->getJson('/api/v1/insights/sources')->assertOk()->json('connectors'))->keyBy('key');
        $this->assertTrue($src['crm']['ready']);
        $this->assertFalse($src['afrigis']['ready']);
        $this->postJson('/api/v1/insights/sources/sarb/test')->assertOk()->assertJsonPath('ok', true);
        $this->assertEquals(10.75, \App\Models\Insights\Rate::prime());
        // Paste a paid key: stored encrypted, never sent back.
        $this->putJson('/api/v1/insights/sources/lightstone', ['enabled' => true, 'credentials' => ['api_key' => 'secret-123', 'lookup_url' => 'https://api.example.test/property?erf={erf}']])
            ->assertOk()->assertJsonPath('ready', true)->assertJsonPath('fields.0.set', true)->assertJsonPath('fields.0.value', null);
        $this->assertStringNotContainsString('secret-123', (string) \DB::table('ins_connectors')->where('key', 'lightstone')->value('credentials'));
        $this->assertSame('secret-123', Connector::for('lightstone')->cred('api_key'));

        // A deeds answer in the provider's own format is mapped into transfers.
        Http::fake(['api.example.test/*' => Http::response(['property' => ['erf' => '99', 'extent' => '1000', 'transfers' => [
            ['RegistrationDate' => '2016-05-03', 'PurchasePrice' => '1250000', 'TitleDeed' => 'T12345/2016', 'BuyerType' => 'Private Person'],
        ]]])]);
        $this->postJson('/api/v1/insights/properties/'.$id.'/deeds')->assertOk()->assertJsonPath('added', 1);
        $this->assertSame('natural', Transfer::where('source', 'lightstone')->sole()->buyer_type);

        // File import through the admin page.
        $csv = UploadedFile::fake()->createWithContent('schools.csv', "NatEMIS,Institution_Name,GIS_Long,GIS_Lat\n1,Test School,28.29,-25.79\n");
        $this->post('/api/v1/insights/imports', ['kind' => 'schools', 'file' => $csv], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('created', 1);
    }

    public function test_home_worth_widget_creates_a_seller_lead_and_report(): void
    {
        Mail::fake();
        $this->sale('10 Oak Street', 1_800_000, now()->subMonths(3)->toDateString(), ['lat' => -25.7901, 'lng' => 28.2901]);
        $this->sale('22 Oak Street', 2_000_000, now()->subMonths(8)->toDateString(), ['lat' => -25.7910, 'lng' => 28.2910]);
        $this->sale('5 Elm Road', 1_700_000, now()->subMonths(14)->toDateString(), ['lat' => -25.7930, 'lng' => 28.2930]);
        $card = \App\Models\AgentCard::forStaff($this->agent);

        $this->get('/insights/worth?agent='.$card->slug)->assertOk()->assertSee('What’s my home worth?', false);
        $t = Crypt::encryptString((string) (time() - 30));
        $res = $this->postJson('/insights/worth', ['t' => $t, 'address' => '14 Oak Street', 'suburb' => 'Garsfontein', 'property_type' => 'house', 'beds' => 3,
            'name' => 'Naledi Seller', 'phone' => '082 555 0000', 'selling' => '3m', 'agent' => $card->slug])->assertOk()->json();
        $this->assertNotNull($res['estimate']);
        $lead = Lead::sole();
        $this->assertSame('valuation', $lead->source);
        $this->assertSame($this->agent->id, $lead->assigned_agent_id);
        $this->assertStringContainsString('Selling in the next 3 months', $lead->enquiry);
        $this->assertSame($lead->id, Report::sole()->lead_id);

        // Bots (instant submit / honeypot) are refused.
        $this->postJson('/insights/worth', ['t' => Crypt::encryptString((string) time()), 'address' => 'x', 'suburb' => 'y', 'property_type' => 'house', 'name' => 'Bot', 'phone' => '0820000000'])->assertStatus(422);
        $this->assertSame(1, Lead::count());
    }
}
