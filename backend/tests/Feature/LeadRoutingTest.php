<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** New unassigned leads go to agents by rule, in turn, skipping suspended agents; agents are told. */
class LeadRoutingTest extends TestCase
{
    use RefreshDatabase;

    public function test_rules_route_leads_in_turn(): void
    {
        $this->seedReference();
        [$a, $b, $c] = [$this->makeAgent(null, 'Agent A'), $this->makeAgent(null, 'Agent B'), $this->makeAgent(null, 'Agent C')];
        $this->actingAs($this->makeUser('admin'));

        $this->postJson('/api/v1/automations/lead-routing', ['name' => 'East', 'priority' => 1, 'areas' => ['Garsfontein', ' Moreleta Park '], 'agent_ids' => [$c->id]])->assertCreated();
        $this->postJson('/api/v1/automations/lead-routing', ['name' => 'Website', 'priority' => 5, 'sources' => ['website', 'valuation'], 'agent_ids' => [$a->id, $b->id]])
            ->assertCreated()->assertJsonPath('sources', ['website', 'valuation']);
        $this->postJson('/api/v1/automations/lead-routing', ['name' => 'Bad', 'agent_ids' => []])->assertUnprocessable();
        $this->getJson('/api/v1/automations/lead-routing')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.areas', ['Garsfontein', 'Moreleta Park']);

        $mk = fn (array $x) => Lead::create($x + ['name' => 'Buyer '.uniqid(), 'source' => 'website']);
        $this->assertSame($c->id, $mk(['interest_description' => '3 bed in garsfontein'])->assigned_agent_id); // area rule first
        $this->assertSame($a->id, $mk([])->assigned_agent_id);
        $this->assertSame($b->id, $mk([])->assigned_agent_id);
        $this->assertSame($a->id, $mk([])->assigned_agent_id); // back to the start

        $a->user->update(['status' => 'suspended']);
        $this->assertSame($b->id, $mk([])->assigned_agent_id);
        $this->assertSame($b->id, $mk([])->assigned_agent_id);

        $this->assertNull($mk(['source' => 'walk_in'])->assigned_agent_id); // no rule matches
        $this->assertSame($c->id, $mk(['assigned_agent_id' => $c->id, 'source' => 'website'])->assigned_agent_id); // already assigned: untouched

        $this->assertTrue(AppNotification::where('user_id', $b->user_id)->where('title', 'like', 'New lead for you:%')->exists());

        $this->actingAs($b->user);
        $this->getJson('/api/v1/automations/lead-routing')->assertForbidden();
    }
}
