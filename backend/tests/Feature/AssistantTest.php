<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Listing;
use App\Services\Insights\Ai;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** AI assistant: drafts from CRM facts only, agents only for their own records, clear message when switched off. */
class AssistantTest extends TestCase
{
    use RefreshDatabase;

    public function test_drafts_use_crm_facts_and_respect_ownership(): void
    {
        $this->seedReference();
        $agent = $this->makeAgent(null, 'Thabo Agent');
        $other = $this->makeAgent(null, 'Other Agent');
        $listing = Listing::create(['title' => '3 bed house with pool', 'suburb' => 'Garsfontein', 'price' => 2450000, 'status' => 'active', 'property_type' => 'house',
            'beds' => 3, 'baths' => 2, 'agent_id' => $agent->id, 'branch_id' => $agent->branch_id]);
        $mine = Lead::create(['name' => 'Naledi Buyer', 'source' => 'website', 'assigned_agent_id' => $agent->id, 'interest_description' => '3 bed in Garsfontein up to R2.5m']);
        $theirs = Lead::create(['name' => 'Someone Else', 'source' => 'website', 'assigned_agent_id' => $other->id]);

        $seen = null;
        $this->mock(Ai::class, function ($m) use (&$seen) {
            $m->shouldReceive('draft')->andReturnUsing(function ($task, $facts, $instructions, $agency, $agentName) use (&$seen) {
                $seen = compact('task', 'facts', 'instructions', 'agency', 'agentName');

                return 'Hi Naledi, the Garsfontein home is still available — can I book you a viewing on Saturday?';
            });
        });

        $this->actingAs($agent->user);
        $this->postJson('/api/v1/ai/draft', ['task' => 'whatsapp', 'subject' => 'lead', 'id' => $mine->id, 'instructions' => 'mention Saturday'])
            ->assertOk()->assertJsonPath('task', 'whatsapp')->assertJson(fn ($j) => $j->where('text', fn ($t) => str_contains($t, 'Saturday'))->etc());
        $this->assertSame('Naledi', $seen['facts']['first_name']);
        $this->assertSame('3 bed in Garsfontein up to R2.5m', $seen['facts']['interested_in']);
        $this->assertSame('Thabo Agent', $seen['agentName']);

        $this->postJson('/api/v1/ai/draft', ['task' => 'listing_description', 'subject' => 'listing', 'id' => $listing->id])->assertOk();
        $this->assertSame(3, $seen['facts']['bedrooms']);
        $this->postJson('/api/v1/ai/draft', ['task' => 'whatsapp', 'subject' => 'lead', 'id' => $theirs->id])->assertForbidden();
        $this->postJson('/api/v1/ai/draft', ['task' => 'poem', 'subject' => 'lead', 'id' => $mine->id])->assertUnprocessable();

        // Managers may draft for anyone's records.
        $this->actingAs($this->makeUser('branch_manager'));
        $this->postJson('/api/v1/ai/draft', ['task' => 'summary', 'subject' => 'lead', 'id' => $theirs->id])->assertOk();
    }

    public function test_switched_off_assistant_explains_what_to_do(): void
    {
        $this->seedReference();
        $agent = $this->makeAgent();
        $lead = Lead::create(['name' => 'A Buyer', 'source' => 'website', 'assigned_agent_id' => $agent->id]);
        $this->actingAs($agent->user);
        $this->postJson('/api/v1/ai/draft', ['task' => 'email', 'subject' => 'lead', 'id' => $lead->id])
            ->assertUnprocessable()->assertJson(fn ($j) => $j->where('message', fn ($m) => str_contains($m, 'Data Sources'))->etc());
    }
}
