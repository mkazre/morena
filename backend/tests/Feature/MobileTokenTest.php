<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Services\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/** The mobile app signs in with a bearer token (no browser session, no Referer/Origin). */
class MobileTokenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
    }

    private function bearer(string $token): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    public function test_token_sign_in_scoped_access_and_revoke(): void
    {
        $agent = $this->makeAgent();
        $other = $this->makeAgent();
        Lead::create(['name' => 'Mine', 'source' => 'website', 'assigned_agent_id' => $agent->id]);
        Lead::create(['name' => 'Not mine', 'source' => 'website', 'assigned_agent_id' => $other->id]);

        $res = $this->postJson('/api/v1/auth/token', ['email' => $agent->user->email, 'password' => 'password', 'device_name' => 'Pixel 8'])
            ->assertOk()->assertJsonPath('user.role', 'agent')->json();
        $this->assertNotEmpty($res['token']);
        $this->assertSame('Mobile: Pixel 8', PersonalAccessToken::first()->name);
        $this->assertTrue(PersonalAccessToken::first()->expires_at->between(now()->addDays(89), now()->addDays(91)));

        $this->bearer($res['token'])->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.id', $agent->user->id);
        $names = collect($this->bearer($res['token'])->getJson('/api/v1/leads')->json('data'))->pluck('name');
        $this->assertSame(['Mine'], $names->all());
        // Writes work without CSRF for token clients.
        $this->bearer($res['token'])->postJson('/api/v1/tasks', ['title' => 'From the app'])->assertOk();

        $this->bearer($res['token'])->postJson('/api/v1/auth/token/revoke')->assertNoContent();
        $this->assertSame(0, PersonalAccessToken::count());
        $this->bearer($res['token'])->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_token_sign_in_with_two_factor_and_lockout(): void
    {
        // The per-minute throttle (10 tries) is covered elsewhere; here we test the 5-strike account lockout.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $user = $this->makeUser('admin', attrs: ['email' => 'boss@example.com']);
        $secret = Totp::secret();
        $user->forceFill(['two_factor_secret' => encrypt($secret), 'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => encrypt(json_encode(['ABCDE-12345']))])->save();
        $base = ['email' => 'boss@example.com', 'password' => 'password', 'device_name' => 'iPhone'];

        $this->postJson('/api/v1/auth/token', $base)->assertOk()->assertExactJson(['two_factor_required' => true]);
        $this->postJson('/api/v1/auth/token', $base + ['code' => '000000'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->postJson('/api/v1/auth/token', $base + ['code' => Totp::code($secret, intdiv(time(), 30))])->assertOk()->assertJsonStructure(['token', 'user']);
        $this->postJson('/api/v1/auth/token', $base + ['code' => 'abcde-12345'])->assertOk();          // recovery code…
        $this->postJson('/api/v1/auth/token', $base + ['code' => 'ABCDE-12345'])->assertUnprocessable(); // …works once

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/token', ['password' => 'wrong'] + $base)->assertUnprocessable();
        }
        $this->postJson('/api/v1/auth/token', $base)->assertUnprocessable()->assertJsonFragment(['Too many failed attempts. Try again after '.$user->fresh()->locked_until->format('H:i').' or reset your password.']);
    }
}
