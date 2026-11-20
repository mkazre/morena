<?php

namespace Tests\Feature;

use App\Platform\Http\PlanGate;
use App\Platform\Models\Plan;
use Tests\Concerns\WithTenancy;
use Tests\TestCase;

/** Packages: modules a plan doesn't include are hidden and blocked; limits stop with an upgrade message. */
class PlanLimitsTest extends TestCase
{
    use WithTenancy;

    public function test_modules_outside_the_plan_are_blocked_and_hidden(): void
    {
        $acme = $this->agency('acme', 'Acme Homes', 'starter');
        $t = $this->adminToken($acme);

        $this->as($acme, $t, 'GET', 'deals')->assertOk();
        $this->as($acme, $t, 'GET', 'rentals')->assertForbidden()->assertJsonPath('module', 'rentals')->assertJsonPath('upgrade', true);
        $this->as($acme, $t, 'GET', 'insights/map')->assertForbidden();
        $this->as($acme, $t, 'GET', 'finance/dashboard')->assertForbidden()->assertJsonPath('module', 'accounting');

        $me = $this->as($acme, $t, 'GET', 'auth/me')->assertOk()->json('plan');
        $this->assertSame('Starter', $me['plan']);
        $this->assertContains('rentals-board', $me['hidden_nav']['keys']);
        $this->assertContains('fin-', $me['hidden_nav']['prefixes']);
        $this->assertNotContains('pipeline', $me['hidden_nav']['keys']);
        $this->assertSame(5, $me['limits']['users']['limit']);
        $this->assertSame(1, $me['limits']['users']['used']);

        // Growth: rentals yes; accounting no — not even through the rentals books.
        $acme->update(['plan_id' => Plan::where('key', 'growth')->value('id')]);
        $this->as($acme, $t, 'GET', 'rentals')->assertOk();
        $this->as($acme, $t, 'GET', 'finance/dashboard', [], ['X-Book' => 'rentals'])->assertForbidden();

        $gate = app(PlanGate::class);
        $this->assertSame('payroll', $gate->moduleFor('finance/payroll/runs'));
        $this->assertSame('accounting', $gate->moduleFor('finance/invoices'));
        $this->assertSame('trust', $gate->moduleFor('finance/dashboard', 'trust'));
        $this->assertNull($gate->moduleFor('tasks'));
    }

    public function test_limits_and_add_ons_and_the_read_only_suspended_state(): void
    {
        $acme = $this->agency('acme', 'Acme Homes', 'starter');
        $t = $this->adminToken($acme);

        foreach (range(2, 5) as $i) {
            $this->as($acme, $t, 'POST', 'users/invite', ['name' => "User $i", 'email' => "u$i@acme.test", 'role' => 'agent'])->assertOk();
        }
        $this->as($acme, $t, 'POST', 'users/invite', ['name' => 'User 6', 'email' => 'u6@acme.test', 'role' => 'agent'])
            ->assertStatus(402)->assertJsonPath('limit', 'users')->assertJsonPath('allowed', 5)
            ->assertJson(fn ($j) => $j->where('message', fn ($m) => str_contains($m, 'Starter plan includes 5 users'))->etc());

        $acme->update(['addons' => ['users' => 2]]);
        $this->as($acme, $t, 'POST', 'users/invite', ['name' => 'User 6', 'email' => 'u6@acme.test', 'role' => 'agent'])->assertOk();

        // Branch limit (Starter: 1).
        $this->as($acme, $t, 'PUT', 'settings', ['branches' => ['Head office', 'Second branch']])->assertStatus(402)->assertJsonPath('limit', 'branches');

        // Suspended: read-only, but billing, signing in and reading still work.
        $acme->update(['status' => 'suspended']);
        $this->as($acme, $t, 'GET', 'leads')->assertOk();
        $this->as($acme, $t, 'POST', 'leads', ['name' => 'New', 'source' => 'website'])->assertStatus(402)->assertJsonPath('suspended', true);
        $this->as($acme, $t, 'GET', 'auth/me')->assertOk();
    }
}
