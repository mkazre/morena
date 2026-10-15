<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\Contract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TasksAndStaffTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        $this->withHeader('Referer', 'http://localhost:8000/auth/Login.html');
    }

    public function test_assigned_task_review_loop(): void
    {
        $boss = $this->makeUser('admin', null, ['name' => 'Principal Boss']);
        $agent = $this->makeAgent(name: 'Kagiso Agent');

        $this->actingAs($boss);
        $t = $this->postJson('/api/v1/tasks', ['title' => 'Collect FICA docs for 12 Oak', 'assigned_to' => $agent->user_id, 'due_at' => now()->addDay()->toIso8601String()])->assertOk()->json();
        $this->assertSame('open', $t['status']);
        $this->assertTrue($t['delegated']);
        $this->assertSame(1, AppNotification::where('user_id', $agent->user_id)->count());
        $this->assertSame('Collect FICA docs for 12 Oak', $this->getJson("/api/v1/tasks/{$t['id']}")->assertOk()->json('title'));
        $this->actingAs($this->makeAgent(name: 'Someone Else')->user);
        $this->getJson("/api/v1/tasks/{$t['id']}")->assertNotFound(); // not theirs

        // The agent can't close it or change what was asked; they reply when done.
        $this->actingAs($agent->user);
        $this->postJson("/api/v1/tasks/{$t['id']}/close")->assertForbidden();
        $this->putJson("/api/v1/tasks/{$t['id']}", ['title' => 'Something else'])->assertOk();
        $this->assertSame('Collect FICA docs for 12 Oak', $this->getJson('/api/v1/tasks')->json('data.0.title'));
        $mine = $this->getJson('/api/v1/tasks')->json('data.0');
        $this->assertTrue($mine['can_submit']);
        $this->assertSame('Principal Boss', $mine['given_by']);
        $this->postJson("/api/v1/tasks/{$t['id']}/updates", ['body' => 'Seller sends ID tomorrow'])->assertOk();
        $done = $this->postJson("/api/v1/tasks/{$t['id']}/respond", ['body' => 'All FICA docs filed on the deal'])->assertOk()->json();
        $this->assertSame('submitted', $done['status']);
        $this->assertSame([], $this->getJson('/api/v1/my-day')->json('tasks')); // off the agent's to-do list

        // The boss reviews: sends it back once, then closes it.
        $this->actingAs($boss);
        $this->assertSame(1, $this->getJson('/api/v1/my-day')->json('tasks_to_review'));
        $given = $this->getJson('/api/v1/tasks?scope=given')->assertOk()->json();
        $this->assertSame(1, $given['counts']['awaiting_my_review']);
        $this->assertSame(['comment', 'submitted'], array_column($given['data'][0]['updates'], 'kind'));
        $this->postJson("/api/v1/tasks/{$t['id']}/send-back", [])->assertStatus(422); // reason required
        $back = $this->postJson("/api/v1/tasks/{$t['id']}/send-back", ['body' => 'Proof of address missing'])->assertOk()->json();
        $this->assertSame('open', $back['status']);

        $this->actingAs($agent->user);
        $this->postJson("/api/v1/tasks/{$t['id']}/toggle")->assertOk(); // tick = submit
        $this->actingAs($boss);
        $closed = $this->postJson("/api/v1/tasks/{$t['id']}/close", ['body' => 'Thanks'])->assertOk()->json();
        $this->assertSame('closed', $closed['status']);
        $this->assertNotNull($closed['completed_at']);
        $this->assertSame(['comment', 'submitted', 'sent_back', 'submitted', 'closed'], array_column($closed['updates'], 'kind'));
        $this->assertCount(1, $this->getJson('/api/v1/tasks?scope=given&status=closed')->json('data'));

        // Own tasks still just tick off.
        $own = $this->postJson('/api/v1/tasks', ['title' => 'Call bank'])->json();
        $this->assertFalse($own['delegated']);
        $this->assertSame('closed', $this->postJson("/api/v1/tasks/{$own['id']}/toggle")->json('status'));
    }

    public function test_inactive_staff_and_contract_renewals(): void
    {
        $hr = $this->makeUser('hr');
        $agent = $this->makeAgent(name: 'Leaving Agent');
        $stay = $this->makeAgent(name: 'Staying Agent');
        $this->actingAs($hr);

        // New contracts default to 12 months; renewing starts the day after it ends.
        $c = $this->postJson('/api/v1/contracts', ['staff_id' => $stay->id, 'type' => 'Independent Contractor', 'start_date' => '2025-11-01'])->assertOk()->json();
        $this->assertSame('2026-10-31', $c['expiry_date']);
        $r = $this->postJson("/api/v1/contracts/{$c['id']}/renew")->assertOk()->json();
        $this->assertSame(['2026-11-01', '2027-10-31'], [$r['start_date'], $r['expiry_date']]);
        $list = collect($this->getJson('/api/v1/contracts')->json('data'));
        $this->assertSame([true, false], $list->sortByDesc('start_date')->pluck('is_current')->values()->all());

        // Marking someone inactive keeps their records, blocks sign-in, and hides them from pickers.
        $old = $this->postJson('/api/v1/contracts', ['staff_id' => $agent->id, 'type' => 'Independent Contractor', 'start_date' => '2024-01-01'])->json();
        $this->putJson("/api/v1/staff/{$agent->id}", ['status' => 'terminated'])->assertOk();
        $this->assertSame('suspended', $agent->user->fresh()->status);
        $this->assertSame(now()->toDateString(), $agent->fresh()->end_date->toDateString());
        $names = fn ($status) => array_column($this->getJson('/api/v1/staff?department=sales&status='.$status)->assertOk()->json('data'), 'name');
        $this->assertSame(['Staying Agent'], $names('active'));
        $this->assertSame(['Leaving Agent'], $names('inactive'));
        $this->assertCount(2, $names('all'));
        $this->assertFalse(collect($this->getJson('/api/v1/contracts')->json('data'))->firstWhere('id', $old['id'])['staff_active']);
        $this->postJson("/api/v1/contracts/{$old['id']}/renew")->assertStatus(422);
        $this->assertNotNull(Contract::find($old['id']));

        $this->postJson('/api/v1/auth/login', ['email' => $agent->user->email, 'password' => 'password'])->assertStatus(422);

        // Reactivating restores sign-in.
        $this->putJson("/api/v1/staff/{$agent->id}", ['status' => 'active'])->assertOk();
        $this->assertSame('active', $agent->user->fresh()->status);
        $this->assertNull($agent->fresh()->end_date);
    }
}
