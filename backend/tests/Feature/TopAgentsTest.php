<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\PipelineStage;
use App\Services\DealService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TopAgentsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        $this->withHeader('Referer', 'http://localhost:8000/auth/Login.html');
    }

    private function moveTo($deal, string $stage): void
    {
        app(DealService::class)->update($deal->fresh(), ['pipeline_stage_id' => PipelineStage::where('name', $stage)->value('id')], null);
    }

    public function test_top_selling_and_listing_agents_by_gross_commission_past_approval(): void
    {
        $deals = app(DealService::class);
        [$a, $b, $c, $lister] = [$this->makeAgent(name: 'Agent A'), $this->makeAgent(name: 'Agent B'), $this->makeAgent(name: 'Agent C'), $this->makeAgent(name: 'Lister L')];
        $mk = fn ($agent, $value, $rate, $stage) => tap($deals->create(['property_title' => "House $value", 'sale_value' => $value, 'commission_rate_percent' => $rate,
            'selling_agent_id' => $agent->id, 'listing_agent_id' => $lister->id], null), fn ($d) => $this->moveTo($d, $stage));

        $mk($a, 2_000_000, 7.5, 'Loan amount approved');        // R150 000 — in progress, past approval: counts
        $mk($b, 3_000_000, 5, 'Lodged at the Deeds Office'); // R150 000 … tie broken by order, then B's second deal
        $mk($b, 1_000_000, 6, 'Loan amount approved');           // + R60 000 → B R210 000
        $mk($c, 9_000_000, 6, 'Submitted to banks');          // not approved yet: doesn't count
        $lost = $mk($c, 1_000_000, 6, 'Loan amount approved');
        $deals->update($lost->fresh(), ['status' => 'lost', 'lost_reason' => 'bond_declined'], null);

        $this->actingAs($this->makeUser('admin'));
        $r = $this->getJson('/api/v1/top-agents?month='.now()->format('Y-m'))->assertOk()->json();
        $this->assertSame('Loan amount approved', $r['stage']['name']);
        $this->assertSame(['Agent B', 'Agent A'], array_column($r['top_selling'], 'name'));
        $this->assertEquals(210000, $r['top_selling'][0]['gross_commission']);
        $this->assertSame(['Lister L'], array_column($r['top_listing'], 'name'));
        $this->assertEquals(360000, $r['top_listing'][0]['gross_commission']);
        $this->assertSame(3, $r['totals']['deals']);
        $this->assertCount(0, $this->getJson('/api/v1/top-agents?month='.now()->subMonth()->format('Y-m'))->json('selling'));

        // Admin changes the rule to count from Submitted to banks → C's R540 000 deal now leads.
        $this->putJson('/api/v1/top-agents/settings', ['stage_id' => PipelineStage::where('name', 'Submitted to banks')->value('id')])->assertOk();
        $this->assertSame('Agent C', $this->getJson('/api/v1/top-agents')->json('top_selling.0.name'));

        $this->actingAs($a->user);
        $this->getJson('/api/v1/top-agents')->assertForbidden();
    }

    public function test_staff_birthday_and_work_anniversary_reminders(): void
    {
        $hr = $this->makeUser('hr');
        $agent = $this->makeAgent(name: 'Birthday Person');
        $agent->update(['date_of_birth' => now()->subYears(30)->toDateString(), 'start_date' => now()->subYears(5)->toDateString()]);
        $soon = $this->makeAgent(name: 'Next Week');
        $soon->update(['date_of_birth' => now()->addDays(7)->subYears(25)->toDateString()]);
        $gone = $this->makeAgent(name: 'Left Already');
        $gone->update(['status' => 'terminated', 'date_of_birth' => now()->subYears(40)->toDateString()]);

        $this->artisan('morena:daily')->assertSuccessful();
        $titles = AppNotification::where('user_id', $hr->id)->pluck('title')->all();
        $this->assertContains("Birthday Person's birthday today", $titles);
        $this->assertContains('Birthday Person — 5 years with the company today', $titles);
        $this->assertTrue(collect($titles)->contains(fn ($t) => str_starts_with($t, "Coming up: Next Week's birthday on")));
        $this->assertFalse(collect($titles)->contains(fn ($t) => str_contains($t, 'Left Already')));

        $this->artisan('morena:daily')->assertSuccessful(); // no duplicates
        $this->assertCount(count($titles), AppNotification::where('user_id', $hr->id)->get());
    }
}
