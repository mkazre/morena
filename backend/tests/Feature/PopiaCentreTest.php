<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** POPIA centre: officer, 30-day requests (withdrawn consent stops marketing), breach register, subject search. */
class PopiaCentreTest extends TestCase
{
    use RefreshDatabase;

    public function test_requests_breaches_and_subject_search(): void
    {
        $this->seedReference();
        $lead = Lead::create(['name' => 'Sipho Client', 'email' => 'sipho@mail.test', 'phone' => '082 111 2222', 'source' => 'website', 'marketing_consent' => true]);
        Client::create(['name' => 'Sipho Client', 'email' => 'sipho@mail.test', 'phone' => '0821112222', 'type' => 'individual', 'marketing_consent' => true]);

        $this->actingAs($this->makeAgent()->user);
        $this->getJson('/api/v1/popia')->assertForbidden();

        $this->actingAs($this->makeUser('admin'));
        $this->putJson('/api/v1/popia/officer', ['name' => 'Thandiwe Owner', 'email' => 'io@agency.test'])->assertOk()->assertJsonPath('officer.name', 'Thandiwe Owner');

        $r = $this->postJson('/api/v1/popia/requests', ['kind' => 'withdraw_consent', 'requester_name' => 'Sipho Client', 'email' => 'sipho@mail.test', 'received_on' => now()->subDays(31)->toDateString()])
            ->assertOk()->json();
        $this->assertSame(now()->subDay()->toDateString(), substr($r['due_on'], 0, 10));
        $this->getJson('/api/v1/popia')->assertJsonPath('overdue', 1)->assertJsonPath('consent.clients.consented', 1);

        $this->putJson('/api/v1/popia/requests/'.$r['id'], ['status' => 'done'])->assertUnprocessable(); // must say what was done
        $this->putJson('/api/v1/popia/requests/'.$r['id'], ['status' => 'done', 'outcome' => 'Removed from all mailings'])->assertOk();
        $this->assertFalse($lead->fresh()->marketing_consent);
        $this->assertNotNull(Client::first()->opted_out_at);
        $this->getJson('/api/v1/popia')->assertJsonPath('overdue', 0)->assertJsonPath('consent.clients.opted_out', 1);

        $this->postJson('/api/v1/popia/breaches', ['title' => 'Laptop stolen from car', 'severity' => 'high', 'people_affected' => 40, 'discovered_at' => now()->toDateString(), 'status' => 'open'])->assertOk();
        $this->getJson('/api/v1/popia')->assertJsonPath('breaches.0.title', 'Laptop stolen from car');

        $found = $this->getJson('/api/v1/popia/subject?phone=+27 82 111 2222')->assertOk()->json();
        $this->assertSame(2, $found['found']);
        $this->assertArrayNotHasKey('id_number', $found['clients'][0]);
        $this->getJson('/api/v1/popia/subject')->assertUnprocessable();
    }
}
