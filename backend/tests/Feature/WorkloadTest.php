<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\Application;
use App\Models\ApplicationInvite;
use App\Models\EmailLog;
use App\Models\Service;
use App\Models\Setting;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Mackenzie: one login with several roles, assignment (manual / round robin), personal links, reassigning, service levels. */
class WorkloadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        $this->withHeader('Referer', 'http://localhost:8000/client/');
    }

    private function as(?User $u): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        if ($u) {
            $this->actingAs($u);
        }
    }

    /** A signed-in client submits a credit check; returns the application. */
    private function apply(string $email, array $extra = []): Application
    {
        $client = User::factory()->create(['email' => $email, 'status' => 'active', 'email_verified_at' => now()]);
        $client->assignRole('client');
        $client->clientProfile()->create(['client_type' => 'individual']);
        $this->as($client);
        $d = $this->withHeader('X-Draft-Token', str_repeat('k', 40))->postJson('/api/v1/portal/drafts', ['service' => 'credit-check', 'answers' => ['full_name' => 'Sipho Dube', 'id_number' => '8001015009087', 'cell' => '0825551234', 'email' => $email]] + $extra)->assertOk();
        $ref = $this->postJson('/api/v1/client/drafts/'.$d->json('id').'/submit', ['consents' => ['popia' => true, 'declaration' => true, 'credit_check' => true]])->assertOk()->json('reference');

        return Application::where('reference', $ref)->firstOrFail();
    }

    public function test_the_admin_adds_their_own_staff_profile_with_their_login_email_and_becomes_a_consultant_too(): void
    {
        $admin = $this->makeUser('admin', attrs: ['email' => 'info@mackenziebonds.com']);
        $this->as($admin);
        $this->postJson('/api/v1/staff', ['name' => 'Kutlwano Morwaagae', 'email' => 'info@mackenziebonds.com', 'role_title' => 'Director', 'department' => 'sales',
            'employment_type' => 'permanent', 'system_role' => 'agent'])->assertCreated();
        $admin->refresh();
        $this->assertTrue($admin->hasRole('admin') && $admin->hasRole('agent'));
        $this->assertNotNull($admin->staff);
        $this->assertSame('admin', $admin->primaryRole()); // still lands on the admin dashboard

        // A profile made earlier with another email moves onto the admin's login.
        $other = $this->makeUser('agent', attrs: ['email' => 'personal@gmail.com']);
        $staff = $other->staff()->create(['role_title' => 'Consultant', 'department' => 'sales']);
        $boss = $this->makeUser('admin', attrs: ['email' => 'boss@mackenziebonds.com']);
        $this->putJson('/api/v1/staff/'.$staff->id, ['email' => 'boss@mackenziebonds.com'])->assertOk();
        $this->assertSame($boss->id, $staff->fresh()->user_id);
        $this->assertTrue($boss->fresh()->hasRole('agent'));
        $this->assertNull(User::find($other->id)); // never signed in, so the spare login is gone
        $this->putJson('/api/v1/staff/'.$admin->staff->id, ['email' => 'boss@mackenziebonds.com'])->assertUnprocessable(); // someone else's staff profile
    }

    public function test_manual_assignment_round_robin_personal_links_and_reassigning(): void
    {
        [$a, $b] = [$this->makeAgent(name: 'Lerato'), $this->makeAgent(name: 'Lesedi')];
        $admin = $this->makeUser('admin');

        // Manual: arrives unassigned, admins are told.
        Setting::current()->update(['assignment_mode' => 'manual']);
        $app = $this->apply('one@example.com');
        $this->assertNull($app->consultant_id);
        $this->assertNull($app->deal->selling_agent_id);
        $this->assertTrue(AppNotification::where('user_id', $admin->id)->where('title', 'like', 'Unassigned application%')->exists());
        $this->assertSame([], collect($this->getJson('/api/v1/portal/services/credit-check')->json('fields'))->where('type', 'consultant')->all()); // no consultant question

        // Round robin: Lerato, then Lesedi, then Lerato.
        Setting::current()->update(['assignment_mode' => 'auto', 'assignment_last_staff_id' => null]);
        $this->assertSame([$a->id, $b->id, $a->id], [$this->apply('two@example.com')->consultant_id, $this->apply('three@example.com')->consultant_id, $this->apply('four@example.com')->consultant_id]);

        // A personal link from Lesedi comes back to Lesedi, whoever is next in turn; the client gets a branded email.
        $this->as($b->user);
        $inv = $this->postJson('/api/v1/invites', ['service_id' => Service::where('slug', 'credit-check')->value('id'), 'client_name' => 'Thabo Nkosi', 'client_email' => 'thabo@example.com', 'send' => true])->assertOk();
        $this->assertStringContainsString('/client/#/apply/credit-check?invite=', $inv->json('url'));
        $this->assertTrue(EmailLog::where('to', 'thabo@example.com')->where('subject', 'like', 'Your Credit check application%')->exists());
        $token = ApplicationInvite::firstOrFail()->token;
        $this->as(null);
        $this->getJson('/api/v1/portal/invites/'.$token)->assertOk()->assertJsonPath('consultant', 'Lesedi')->assertJsonPath('client_email', 'thabo@example.com');
        $viaLink = $this->apply('thabo@example.com', ['invite' => $token]);
        $this->assertSame($b->id, $viaLink->consultant_id);
        $this->assertNotNull(ApplicationInvite::first()->used_at);

        // Reassign (Lerato is out of office): both are told; consultants can't reassign.
        $this->as($b->user);
        $this->postJson('/api/v1/applications/'.$viaLink->id.'/assign', ['staff_id' => $a->id])->assertForbidden();
        $this->as($admin);
        $this->postJson('/api/v1/applications/'.$viaLink->id.'/assign', ['staff_id' => $a->id, 'reason' => 'Out of office'])->assertOk();
        $this->assertSame($a->id, $viaLink->fresh()->consultant_id);
        $this->assertSame($a->id, $viaLink->deal->fresh()->selling_agent_id);
        $this->assertTrue(AppNotification::where('user_id', $a->user_id)->where('title', 'like', '%is now yours%')->exists());
        $this->assertTrue(AppNotification::where('user_id', $b->user_id)->where('title', 'like', '%moved to Lerato%')->exists());
    }

    public function test_service_levels_flag_overdue_work_and_alert_once(): void
    {
        $agent = $this->makeAgent(name: 'Lerato');
        $admin = $this->makeUser('admin');
        Setting::current()->update(['assignment_mode' => 'manual']);
        $app = $this->apply('late@example.com');
        $this->travel(5)->hours();

        $this->as($admin);
        $sla = $this->getJson('/api/v1/sla')->assertOk();
        $this->assertEqualsCanonicalizing(['assign_hours', 'first_response_hours'], collect($sla->json('breaches'))->pluck('kind')->all());
        $this->assertSame(1, $sla->json('totals.unassigned'));
        $this->putJson('/api/v1/sla', ['targets' => ['assign_hours' => 8, 'first_response_hours' => 8]])->assertOk();
        $this->assertSame([], $this->getJson('/api/v1/sla')->json('breaches'));

        // Assigned but untouched past the target → the consultant is alerted once; a message counts as the first response.
        $this->putJson('/api/v1/sla', ['targets' => ['first_response_hours' => 2]])->assertOk();
        $this->postJson('/api/v1/applications/'.$app->id.'/assign', ['staff_id' => $agent->id])->assertOk();
        app(\App\Services\Bonds\Workload::class)->alert();
        app(\App\Services\Bonds\Workload::class)->alert();
        $this->assertSame(1, AppNotification::where('user_id', $agent->user_id)->where('type', 'sla')->count());
        $this->as($agent->user);
        $this->assertSame(1, count($this->getJson('/api/v1/sla')->json('breaches')));
        $this->postJson('/api/v1/applications/'.$app->id.'/messages', ['body' => 'Hi, I will call you today.'])->assertOk();
        $this->assertSame([], $this->getJson('/api/v1/sla')->json('breaches'));
    }
}
