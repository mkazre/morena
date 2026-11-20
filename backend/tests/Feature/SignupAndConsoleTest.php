<?php

namespace Tests\Feature;

use App\Models\User;
use App\Platform\Mail\PlatformMessage;
use App\Platform\Models\PlatformUser;
use App\Platform\Models\Tenant;
use App\Platform\Tenancy;
use App\Services\Totp;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\WithTenancy;
use Tests\TestCase;

/** Website sign-up → a working workspace; find-my-workspace; sales leads; the platform console with 2FA and support sign-in. */
class SignupAndConsoleTest extends TestCase
{
    use WithTenancy;

    private const C = 'http://crm.test/';

    private function signup(array $over = [])
    {
        return $this->postJson(self::C.'api/public/signup', $over + ['plan' => 'growth', 'billing_cycle' => 'annual', 'company_name' => 'Acme Homes', 'slug' => 'acme',
            'ppra_number' => 'F12345', 'province' => 'Gauteng', 'agents' => 12, 'name' => 'Ayanda Acme', 'email' => 'Ayanda@Acme.test', 'mobile' => '082 000 0000',
            'password' => 'Str0ngPassw0rd!', 'terms' => true, 'popia' => true]);
    }

    public function test_website_signup_sets_up_a_working_workspace(): void
    {
        Mail::fake();
        $plans = $this->getJson(self::C.'api/public/plans')->assertOk()->json();
        $this->assertSame(['starter', 'growth', 'pro'], array_column($plans['plans'], 'key'));
        $this->assertSame(3999, $plans['plans'][1]['price_monthly']);

        $this->getJson(self::C.'api/public/slug-available?slug=acme')->assertJsonPath('available', true)->assertJsonPath('preview', 'acme.crm.test');
        $this->getJson(self::C.'api/public/slug-available?slug=www')->assertJsonPath('available', false);

        $this->signup(['password' => 'short', 'terms' => false])->assertUnprocessable()->assertJsonValidationErrors(['password', 'terms']);
        $this->signup(['website' => 'http://spam'])->assertStatus(202);
        $this->assertSame(0, Tenant::count());

        $id = $this->signup()->assertCreated()->assertJsonPath('workspace', 'acme.crm.test')->json('id');
        $status = $this->getJson(self::C.'api/public/signup/'.$id)->assertOk()->json();
        $this->assertSame('ready', $status['status']);
        $this->assertTrue(collect($status['steps'])->every('done'));
        $this->assertStringStartsWith('https://acme.crm.test/auth/Login.html', $status['url']);

        $t = Tenant::find($id);
        $this->assertSame('trialing', $t->status);
        $this->assertSame('growth', $t->plan->key);
        $this->assertSame('annual', $t->billing_cycle);
        $this->assertArrayNotHasKey('password_hash', $t->data); // the password lives only in the agency's own database
        app(Tenancy::class)->run($t, function () {
            $u = User::where('email', 'ayanda@acme.test')->sole();
            $this->assertTrue(Hash::check('Str0ngPassw0rd!', $u->password));
            $this->assertSame('active', $u->status);
            $this->assertTrue($u->hasRole('admin'));
        });
        Mail::assertSent(PlatformMessage::class, fn ($m) => str_contains($m->subjectLine, 'Your workspace is ready') && $m->hasTo('ayanda@acme.test'));
        $this->signup()->assertUnprocessable()->assertJsonValidationErrors('slug'); // taken now

        $this->assertSame(1, DB::connection('central')->table('workspace_users')->count(), 'directory');
        // Find my workspace: emailed, never shown on screen.
        $this->postJson(self::C.'api/public/find-workspace', ['email' => 'AYANDA@acme.test'])->assertOk();
        Mail::assertSent(PlatformMessage::class, fn ($m) => str_contains($m->subjectLine, 'workspaces') && str_contains(implode(' ', $m->lines), 'https://acme.crm.test/'));
        $sent = Mail::sent(PlatformMessage::class)->count();
        $this->postJson(self::C.'api/public/find-workspace', ['email' => 'nobody@else.test'])->assertOk()->assertJsonPath('message', fn ($m) => str_starts_with($m, 'If that address'));
        $this->assertSame($sent, Mail::sent(PlatformMessage::class)->count());

        // The mobile app looks the workspace up by its address.
        $this->getJson(self::C.'api/public/workspace/acme')->assertOk()->assertJsonPath('name', 'Acme Homes')->assertJsonPath('api', 'https://acme.crm.test/api/v1')
            ->assertJsonPath('brand.primary', '#7a1528');
        $this->getJson(self::C.'api/public/workspace/nope')->assertNotFound();

        // Contact and demo requests reach sales.
        $this->postJson(self::C.'api/public/demo', ['name' => 'Ben', 'email' => 'ben@agency.test', 'company' => 'Ben Realty', 'date' => '2026-12-01', 'time' => '10:00'])->assertOk();
        $this->assertSame('demo', DB::connection('central')->table('platform_leads')->value('kind'));

        // None of this exists inside an agency's address.
        $this->getJson('http://acme.crm.test/api/public/plans')->assertNotFound();
    }

    public function test_console_needs_two_factor_and_support_sign_in_is_one_time(): void
    {
        Mail::fake();
        $acme = $this->agency('acme', 'Acme Homes');
        Artisan::call('platform:user', ['email' => 'ops@platform.test', 'name' => 'Ops', '--role' => 'owner']);
        preg_match('/temporary password: (\S+)/', Artisan::output(), $m);
        $pw = $m[1];

        $this->getJson(self::C.'platform/api/dashboard')->assertUnauthorized();
        $this->postJson(self::C.'platform/api/login', ['email' => 'ops@platform.test', 'password' => 'wrong'])->assertUnprocessable();
        $setup = $this->postJson(self::C.'platform/api/login', ['email' => 'ops@platform.test', 'password' => $pw])->assertOk()->assertJsonPath('needs_setup', true)->json();
        $this->assertStringStartsWith('otpauth://totp/', $setup['uri']);
        $this->getJson(self::C.'platform/api/dashboard')->assertUnauthorized(); // not signed in yet
        $secret = PlatformUser::first()->two_factor_secret;
        $this->postJson(self::C.'platform/api/login', ['email' => 'ops@platform.test', 'password' => $pw, 'code' => '000000'])->assertUnprocessable();
        $this->postJson(self::C.'platform/api/login', ['email' => 'ops@platform.test', 'password' => $pw, 'code' => Totp::code($secret, (int) floor(time() / 30))])->assertOk();

        $this->getJson(self::C.'platform/api/dashboard')->assertOk()->assertJsonPath('counts.trialing', 1);
        $this->getJson(self::C.'platform/api/tenants?q=acme')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson(self::C.'platform/api/tenants/'.$acme->id.'/action', ['action' => 'extend_trial', 'days' => 10, 'reason' => 'Big agency'])->assertOk();
        $this->assertTrue(Tenant::find($acme->id)->trial_ends_at->gt(now()->addDays(20)));
        $this->getJson(self::C.'platform/api/plans')->assertOk();
        $this->putJson(self::C.'platform/api/plans/1', ['name' => 'Starter', 'price_monthly' => 1599, 'price_annual' => 15990, 'trial_days' => 14,
            'modules' => ['sales', 'clients'], 'limits' => ['users' => 6]])->assertOk()->assertJsonPath('price_monthly', 159900)->assertJsonPath('limits.users', 6);

        // Support sign-in: a one-time link, logged on both sides.
        $url = $this->postJson(self::C.'platform/api/tenants/'.$acme->id.'/impersonate', ['reason' => 'Help with commission set-up'])->assertOk()->json('url');
        $this->assertStringStartsWith('https://acme.crm.test/platform-sso?token=', $url);
        $local = str_replace('https://', 'http://', $url);
        $this->get($local)->assertRedirect('/admin/Dashboard.html');
        $this->get($local)->assertForbidden();
        $this->assertTrue(Tenant::find($acme->id)->events()->where('type', 'console.impersonate')->exists());
        app(Tenancy::class)->run($acme, fn () => $this->assertTrue(\App\Models\AuditLog::where('label', 'like', 'Support sign-in%')->exists()));

        // Console routes don't exist inside an agency.
        $this->getJson('http://acme.crm.test/platform/api/me')->assertNotFound();
    }
}
