<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\Lead;
use App\Models\Listing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Show-day QR sign-in: visitors become leads for the listing agent; bots and other agents are kept out. */
class ShowdayTest extends TestCase
{
    use RefreshDatabase;

    public function test_visitors_sign_in_and_become_leads(): void
    {
        $this->seedReference();
        $agent = $this->makeAgent(null, 'Listing Agent');
        $listing = Listing::create(['title' => '12 Oak Street', 'suburb' => 'Garsfontein', 'price' => 1950000, 'status' => 'active', 'property_type' => 'house',
            'agent_id' => $agent->id, 'branch_id' => $agent->branch_id]);

        $this->actingAs($this->makeAgent(null, 'Other')->user);
        $this->getJson('/api/v1/listings/'.$listing->id.'/showday')->assertForbidden();

        $this->actingAs($agent->user);
        $url = $this->getJson('/api/v1/listings/'.$listing->id.'/showday')->assertOk()->assertJsonCount(0, 'visitors')->json('url');
        $this->assertSame($url, $this->getJson('/api/v1/listings/'.$listing->id.'/showday')->json('url')); // same link every time
        $path = parse_url($url, PHP_URL_PATH);
        $this->app["auth"]->forgetGuards(); // a visitor, not signed in

        $this->get($path)->assertOk()->assertSee('Welcome to the show day')->assertSee('12 Oak Street');
        $this->get('/showday/'.str_repeat('x', 32))->assertNotFound();

        $t = now()->timestamp - 30;
        $this->post($path, ['name' => 'Bot', 'phone' => '1', 'website' => 'spam', 't' => $t])->assertRedirect();
        $this->post($path, ['name' => 'Too Fast', 'phone' => '1', 't' => now()->timestamp])->assertRedirect();
        $this->post($path, ['name' => 'No Contact', 't' => $t])->assertSessionHasErrors('phone');
        $this->assertSame(0, Lead::count());

        $this->post($path, ['name' => 'Lerato Visitor', 'phone' => '082 555 0101', 'position' => 'Pre-approved for a bond', 'consent' => '1', 't' => $t])
            ->assertRedirect()->assertSessionHas('showday_done', $listing->id);
        $lead = Lead::sole();
        $this->assertSame('showday', $lead->source);
        $this->assertSame($agent->id, $lead->assigned_agent_id);
        $this->assertTrue($lead->marketing_consent);
        $this->assertSame('Show day: 12 Oak Street — Pre-approved for a bond', $lead->interest_description);
        $this->assertTrue(AppNotification::where('user_id', $agent->user_id)->where('title', 'like', 'Lerato Visitor signed in%')->exists());

        $this->actingAs($agent->user);
        $this->getJson('/api/v1/listings/'.$listing->id.'/showday')->assertJsonPath('visitors.0.name', 'Lerato Visitor');
    }
}
