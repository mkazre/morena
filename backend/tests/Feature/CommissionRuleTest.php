<?php

namespace Tests\Feature;

use App\Models\PipelineStage;
use App\Services\DealService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommissionRuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        $this->withHeader('Referer', 'http://localhost:8000/auth/Login.html');
    }

    private function stage(string $name): int
    {
        return PipelineStage::where('name', $name)->value('id');
    }

    public function test_custom_commission_kicks_in_at_its_stage(): void
    {
        $agent = $this->makeAgent();
        $deals = app(DealService::class);
        // R3m at 6% = R180 000; junior split 40%.
        $deal = $deals->create(['property_title' => '1 Rule Rd', 'sale_value' => 3_000_000, 'commission_rate_percent' => 6, 'selling_agent_id' => $agent->id], null);

        $this->actingAs($agent->user);
        $this->postJson("/api/v1/deals/{$deal->id}/commission-rules", ['pipeline_stage_id' => $this->stage('Submitted to banks'), 'type' => 'amount', 'value' => 150000])->assertForbidden();

        $this->actingAs($this->makeUser('admin'));
        $r = $this->postJson("/api/v1/deals/{$deal->id}/commission-rules", ['pipeline_stage_id' => $this->stage('Submitted to banks'), 'type' => 'amount', 'value' => 150000,
            'agent_split_percent' => 60, 'note' => 'Seller negotiated a fixed fee'])->assertOk()->json();
        // Not reached yet → still 6%.
        $this->assertEquals(180000, $r['commission']['commission_amount']);
        $this->assertFalse($r['commission_rules'][0]['reached']);

        // Reaching Submitted to banks applies it: R150 000, agent 60%.
        $deals->update($deal->fresh(), ['pipeline_stage_id' => $this->stage('Submitted to banks')], null);
        $show = $this->getJson("/api/v1/deals/{$deal->id}")->json();
        $this->assertEquals(150000, $show['commission']['commission_amount']);
        $this->assertEquals(90000, $show['commission']['agent_share']);
        $this->assertEquals(60, $show['commission']['agent_split_percent']);
        $this->assertTrue($show['commission_rules'][0]['active']);
        $this->assertStringContainsString('Custom commission applied from Submitted to banks', implode(' | ', array_column($show['activity'], 'text')));

        // A later-stage % rule takes over once reached.
        $this->postJson("/api/v1/deals/{$deal->id}/commission-rules", ['pipeline_stage_id' => $this->stage('Lodged at the Deeds Office'), 'type' => 'percent', 'value' => 5])->assertOk();
        $this->assertEquals(150000, $this->getJson("/api/v1/deals/{$deal->id}")->json('commission.commission_amount'));
        $deals->update($deal->fresh(), ['pipeline_stage_id' => $this->stage('Lodged at the Deeds Office')], null);
        $show = $this->getJson("/api/v1/deals/{$deal->id}")->json();
        $this->assertEquals(150000, $show['commission']['commission_amount']); // 5% of R3m
        $this->assertSame(['Superseded', 'Applied'], array_map(fn ($x) => $x['active'] ? 'Applied' : 'Superseded', $show['commission_rules']));

        // Removing the rules goes back to the deal rate.
        foreach ($show['commission_rules'] as $rule) {
            $this->deleteJson("/api/v1/deals/{$deal->id}/commission-rules/{$rule['id']}")->assertOk();
        }
        $this->assertEquals(180000, $this->getJson("/api/v1/deals/{$deal->id}")->json('commission.commission_amount'));
    }

    public function test_deal_shows_advances_and_balance(): void
    {
        $agent = $this->makeAgent();
        $agent->update(['commission_tax_method' => 'fixed', 'commission_tax_percent' => 20]);
        $deal = app(DealService::class)->create(['property_title' => '2 Bridge St', 'sale_value' => 1_000_000, 'commission_rate_percent' => 6, 'selling_agent_id' => $agent->id], null);
        $this->actingAs($this->makeUser('admin'));
        $c = $deal->fresh()->commission; // R60 000; agent 40% = R24 000
        $this->postJson("/api/v1/commissions/{$c->id}/pay", ['kind' => 'advance', 'paid_on' => now()->toDateString(), 'amounts' => ['agent|'.$agent->id => 10000]])->assertOk();
        $show = $this->getJson("/api/v1/deals/{$deal->id}")->json('commission');
        $this->assertEquals(10000, $show['paid_total']);
        $this->assertEquals(14000, $show['outstanding']);
        $this->assertSame('Commission advance (bridging)', $show['payments'][0]['kind_label']);
        $this->assertTrue($show['can_pay']);
    }
}
