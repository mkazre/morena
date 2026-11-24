<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Platform\Billing\Billing;
use App\Platform\Mail\PlatformMessage;
use App\Platform\Models\Invoice;
use App\Platform\Models\Payment;
use App\Platform\Models\Plan;
use App\Platform\Models\PlatformUser;
use App\Platform\Models\Tenant;
use App\Platform\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\WithTenancy;
use Tests\TestCase;

/** The platform console: roles, agencies, billing by hand, sales, messages, system and settings. */
class ConsoleTest extends TestCase
{
    use WithTenancy;

    private const A = 'http://crm.test/platform/api/';

    private function staff(string $role = 'owner'): PlatformUser
    {
        $u = PlatformUser::create(['name' => ucfirst($role), 'email' => $role.Str::random(4).'@platform.test', 'password' => 'Passw0rd-12345', 'role' => $role, 'two_factor_secret' => 'ABCDEFGHIJKLMNOP', 'two_factor_confirmed_at' => now()]);
        $this->who = $u;

        return $u;
    }

    private ?PlatformUser $who = null;

    /** Signed in to the console for its API only (switching agencies inside a request forgets a faked sign-in). */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        \Illuminate\Support\Facades\Auth::forgetGuards();
        str_contains($uri, '/platform/api/') && $this->who ? $this->actingAs($this->who->fresh(), 'platform') : \Illuminate\Support\Facades\Auth::shouldUse('web');

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    private function act(Tenant $t, string $action, array $d = [])
    {
        return $this->postJson(self::A.'tenants/'.$t->id.'/action', ['action' => $action] + $d);
    }

    public function test_roles_limit_what_people_change_and_removed_staff_are_signed_out(): void
    {
        $acme = Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'status' => 'active', 'database' => 't_acme', 'email' => 'a@acme.test', 'plan_id' => 1]);
        $this->staff('sales');
        $this->getJson(self::A.'tenants')->assertOk();
        $this->postJson(self::A.'leads', ['name' => 'L', 'email' => 'l@x.test'])->assertOk();
        $this->act($acme, 'suspend')->assertForbidden();
        $this->act($acme, 'credit', ['amount' => 10])->assertForbidden();
        $this->putJson(self::A.'settings', ['product_name' => 'X'])->assertForbidden();
        $this->postJson(self::A.'users', ['name' => 'X', 'email' => 'x@x.test', 'role' => 'owner'])->assertForbidden();
        $this->postJson(self::A.'tenants/'.$acme->id.'/impersonate', ['reason' => 'just looking'])->assertForbidden();

        $this->staff('finance');
        $this->act($acme, 'credit', ['amount' => 10])->assertOk();
        $this->act($acme, 'suspend')->assertForbidden();
        $this->getJson(self::A.'tenants/'.$acme->id.'/backups/2026-01-01-000000.sql.gz')->assertForbidden();
        $this->postJson(self::A.'tasks', ['task' => 'billing:run'])->assertForbidden();

        $owner = $this->staff();
        $this->putJson(self::A.'users/'.$owner->id, ['is_active' => false])->assertUnprocessable(); // the last owner stays
        $new = $this->postJson(self::A.'users', ['name' => 'Two', 'email' => 'Two@x.test', 'role' => 'support'])->assertOk()->json();
        $this->assertSame(16, strlen($new['temporary_password']));
        $this->putJson(self::A.'users/'.$new['id'], ['is_active' => false])->assertOk();
        $this->postJson(self::A.'login', ['email' => 'two@x.test', 'password' => $new['temporary_password']])->assertUnprocessable();
        $this->who = PlatformUser::find($new['id']);
        $this->getJson(self::A.'dashboard')->assertUnauthorized();
    }

    public function test_own_price_credit_invoices_and_payments_by_hand(): void
    {
        Mail::fake();
        $t = Tenant::create(['slug' => 'big', 'name' => 'Big Group', 'status' => 'trialing', 'database' => 't_big', 'email' => 'ap@big.test', 'plan_id' => 1, 'trial_ends_at' => now()->addDay(), 'provisioned_at' => now()]);
        $this->staff();
        // Enterprise has no list price: an own price is what gets billed.
        $this->act($t, 'set_plan', ['plan' => 'enterprise', 'cycle' => 'monthly', 'custom_price' => 12500])->assertOk()->assertJsonPath('tenant.price', 12500);
        $this->act($t, 'set_addons', ['addons' => ['users' => 2, 'nonsense' => 9]])->assertOk()->assertJsonPath('tenant.monthly', 12798)->assertJsonPath('tenant.addons', ['users' => 2]);
        $this->act($t, 'set_addons', ['addons' => []])->assertOk();
        $this->act($t, 'credit', ['amount' => 500, 'reason' => 'Goodwill'])->assertOk()->assertJsonPath('tenant.credit', 500);
        $this->act($t, 'credit', ['amount' => -501])->assertUnprocessable();
        $inv = app(Billing::class)->invoiceForPeriod($t->fresh(), now());
        $this->assertSame(1200000, $inv->total_cents);

        $this->act($t, 'mark_paid', ['invoice_id' => $inv->id, 'method' => 'eft', 'reference' => 'FNB 9', 'paid_on' => now()->toDateString()])->assertOk()->assertJsonPath('tenant.status', 'active');
        $this->assertSame(['eft', 'complete'], [Payment::sole()->method, Payment::sole()->status]);
        $this->act($t, 'mark_paid', ['invoice_id' => $inv->id])->assertUnprocessable(); // once
        $this->assertSame('paid', $inv->fresh()->status);

        // Anything outside the package.
        $this->act($t, 'create_invoice', ['description' => 'Migration', 'lines' => [['label' => 'Data', 'amount' => 1150]], 'send' => true])->assertOk();
        $extra = Invoice::where('description', 'Migration')->sole();
        $this->assertSame([115000, 15000, 'open'], [$extra->total_cents, $extra->vat_cents, $extra->status]);
        Mail::assertSent(PlatformMessage::class, fn ($m) => str_contains($m->subjectLine, $extra->number));
        $this->act($t, 'create_invoice', ['description' => 'Bad', 'lines' => [['label' => 'X', 'amount' => -5]]])->assertUnprocessable();
        $this->get(self::A.'invoices/'.$extra->id)->assertOk()->assertSee('Tax invoice');
        $this->act($t, 'void_invoice', ['invoice_id' => $extra->id, 'reason' => 'Mistake'])->assertOk();

        // Paying something extra leaves the paid-until date alone.
        $until = $t->fresh()->current_period_end->toDateString();
        $this->act($t, 'create_invoice', ['description' => 'Training', 'lines' => [['label' => 'Day', 'amount' => 2300]]])->assertOk();
        $this->act($t, 'mark_paid', ['invoice_id' => Invoice::where('description', 'Training')->sole()->id])->assertOk()->assertJsonPath('tenant.status', 'active');
        $this->assertSame($until, $t->fresh()->current_period_end->toDateString());
        $trial = Tenant::create(['slug' => 'tri', 'name' => 'Tri', 'status' => 'trialing', 'database' => 't_tri', 'plan_id' => 1, 'trial_ends_at' => now()->addDays(5)]);
        $this->act($trial, 'create_invoice', ['description' => 'Migrate', 'lines' => [['label' => 'Data', 'amount' => 100]]])->assertOk();
        $this->act($trial, 'mark_paid', ['invoice_id' => Invoice::where('description', 'Migrate')->sole()->id])->assertOk()->assertJsonPath('tenant.status', 'trialing');

        // Another agency's invoice can't be touched through this one.
        $other = Tenant::create(['slug' => 'oth', 'name' => 'Other', 'status' => 'active', 'database' => 't_oth']);
        $this->act($other, 'void_invoice', ['invoice_id' => $inv->id])->assertNotFound();
        // Same package and cycle keeps the own price; a listed package goes back to its own.
        app(Billing::class)->changePlan($t->fresh(), Plan::where('key', 'enterprise')->first(), 'monthly');
        $this->assertSame(1250000, $t->fresh()->custom_price_cents);
        app(Billing::class)->changePlan($t->fresh(), Plan::where('key', 'pro')->first(), 'monthly');
        $this->assertNull($t->fresh()->custom_price_cents);

        $this->assertTrue(DB::connection('central')->table('platform_audit')->where('event', 'mark_paid')->exists());
        $this->getJson(self::A.'invoices')->assertOk()->assertJsonPath('totals.open_count', 0);
        $this->getJson(self::A.'payments')->assertOk();
        $t->fresh()->update(['addons' => ['storage_gb' => 10]]);
        $this->getJson(self::A.'dashboard')->assertOk()->assertJsonPath('paying', 2);
    }

    public function test_helping_people_notes_backups_and_live_usage_inside_one_agency(): void
    {
        Mail::fake();
        Notification::fake();
        Storage::fake('backups');
        $t = $this->agency('acme', 'Acme Homes', 'growth');
        $other = $this->agency('beta', 'Beta Homes');
        $me = $this->staff();

        $live = $this->getJson(self::A.'tenants/'.$t->id.'/live')->assertOk()->json();
        $this->assertSame(1, collect($live['limits'])->firstWhere('key', 'users')['used']);
        $this->assertSame(20, collect($live['limits'])->firstWhere('key', 'users')['limit']);
        $this->assertFalse(app(Tenancy::class)->active());

        $p = $this->getJson(self::A.'tenants/'.$t->id.'/people')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->postJson(self::A.'tenants/'.$t->id.'/people/'.$p['id'], ['do' => 'suspend'])->assertOk();
        $this->postJson(self::A.'tenants/'.$t->id.'/people/'.$p['id'], ['do' => 'restore'])->assertOk();
        $this->postJson(self::A.'tenants/'.$t->id.'/people/'.$p['id'], ['do' => 'password_link'])->assertOk()->assertJsonPath('message', 'Password link sent to boss@acme.test');
        app(Tenancy::class)->run($t, function () use ($me) {
            $u = User::first();
            $this->assertSame('active', $u->status);
            $this->assertTrue(AuditLog::where('event', 'support')->whereNull('user_id')->where('label', 'like', '%'.$me->email.'%')->exists());
            Notification::assertSentTo($u, \Illuminate\Auth\Notifications\ResetPassword::class);
        });
        app(Tenancy::class)->run($other, fn () => $this->assertFalse(AuditLog::where('event', 'support')->exists()));

        $n = $this->postJson(self::A.'tenants/'.$t->id.'/notes', ['body' => 'VIP'])->assertOk()->json('notes.0');
        $this->putJson(self::A.'tenants/'.$t->id.'/notes/'.$n['id'], ['pinned' => true])->assertOk()->assertJsonPath('notes.0.pinned', true);
        $this->deleteJson(self::A.'tenants/'.$other->id.'/notes/'.$n['id'])->assertNotFound();

        $b = $this->postJson(self::A.'tenants/'.$t->id.'/backups')->assertOk()->assertJsonCount(1, 'data')->json('data.0.file');
        $this->get(self::A.'tenants/'.$t->id.'/backups/'.$b)->assertOk();
        $this->get(self::A.'tenants/'.$other->id.'/backups/'.$b)->assertNotFound();
        $this->get(self::A.'tenants/'.$t->id.'/backups/..%2F..%2Fx.sql.gz')->assertNotFound();
        $this->putJson(self::A.'tenants/'.$t->id, ['name' => 'Acme Group', 'tags' => ['vip'], 'account_manager_id' => $me->id])->assertOk()->assertJsonPath('tenant.manager.name', 'Owner');
    }

    public function test_leads_become_agencies_and_messages_reach_the_right_workspaces(): void
    {
        Mail::fake();
        foreach (['support', 'sales', 'finance'] as $r) {
            $this->staff($r); // so our own ids don't happen to match the agency's
        }
        $me = $this->staff();
        $id = $this->postJson(self::A.'leads', ['name' => 'Lerato', 'email' => 'L@new.test', 'company' => 'New Homes', 'value' => 1499, 'assigned_to' => $me->id])->assertOk()->json('lead.id');
        $this->putJson(self::A.'leads/'.$id, ['status' => 'lost', 'lost_reason' => 'Too small'])->assertOk()->assertJsonPath('notes.0.body', 'Moved to Lost: Too small');
        $this->postJson(self::A.'leads/'.$id.'/notes', ['body' => 'Called', 'kind' => 'call'])->assertOk();
        $t = $this->postJson(self::A.'tenants', ['slug' => 'newhomes', 'name' => 'New Homes', 'email' => 'l@new.test', 'admin_name' => 'Lerato', 'plan' => 'starter', 'trial_days' => 30, 'lead_id' => $id])->assertOk()->json('tenant');
        $this->assertSame('trialing', $t['status']);
        app(Tenancy::class)->run(Tenant::find($t['id']), fn () => $this->assertSame(0, AuditLog::whereNotNull('user_id')->count()));
        $this->getJson(self::A.'leads/'.$id)->assertJsonPath('lead.status', 'won')->assertJsonPath('tenant.name', 'New Homes');
        $this->postJson(self::A.'tenants', ['slug' => 'newhomes', 'name' => 'X', 'email' => 'x@x.test', 'admin_name' => 'X', 'plan' => 'starter'])->assertUnprocessable()->assertJsonValidationErrors('slug');

        $beta = $this->agency('beta', 'Beta', 'growth');
        $this->postJson(self::A.'announcements', ['title' => 'For starters', 'tone' => 'info', 'is_active' => true, 'audience' => ['plans' => ['starter'], 'statuses' => []], 'link_url' => 'javascript:alert(1)'])->assertUnprocessable();
        $this->postJson(self::A.'announcements', ['title' => 'For starters', 'tone' => 'info', 'is_active' => true, 'audience' => ['plans' => ['starter'], 'statuses' => []]])->assertOk()->assertJsonPath('announcements.0.reach', 1)->assertJsonPath('announcements.0.state', 'live');
        $this->postJson(self::A.'announcements', ['title' => 'Later', 'tone' => 'warning', 'is_active' => true, 'starts_at' => now()->addDay()->toIso8601String()])->assertOk();
        $seen = fn (Tenant $x) => array_column($this->as($x, $this->adminToken($x), 'GET', 'auth/me')->assertOk()->json('plan.announcements'), 'title');
        $this->assertSame(['For starters'], $seen(Tenant::find($t['id'])));
        $this->assertSame([], $seen($beta));

        app(Tenancy::class)->end();
        $this->postJson(self::A.'broadcasts', ['subject' => 'News', 'body' => "One\n\nTwo", 'test' => true])->assertOk();
        Mail::assertSent(PlatformMessage::class, fn ($m) => $m->hasTo($me->email));
        $this->postJson(self::A.'broadcasts', ['subject' => 'News', 'body' => 'Hi', 'audience' => ['plans' => ['growth']]])->assertOk()->assertJsonPath('broadcasts.0.recipients', 1);
        Mail::assertQueued(PlatformMessage::class, fn ($m) => $m->hasTo('boss@beta.test'));
    }

    public function test_settings_packages_jobs_and_the_activity_log(): void
    {
        $this->staff();
        $this->putJson(self::A.'settings', ['suspend_after_days' => 10, 'lock_after_days' => 9])->assertUnprocessable()->assertJsonValidationErrors('lock_after_days');
        $this->putJson(self::A.'settings', ['legal_name' => 'Our Company (Pty) Ltd', 'signups_open' => false, 'retry_days' => [2, 4], 'support_whatsapp' => '2782'])->assertOk();
        $this->assertSame([2, 4], config('platform.billing.retry_days'));
        $this->getJson('http://crm.test/api/public/plans')->assertJsonPath('signups_open', false)->assertJsonPath('support.whatsapp', '2782');
        $this->postJson('http://crm.test/api/public/signup', ['plan' => 'starter'])->assertUnprocessable()->assertJsonPath('message', 'We are not taking new sign-ups right now. Book a demo and we’ll be in touch.');
        $this->putJson(self::A.'settings', ['legal_name' => null, 'signups_open' => true])->assertOk();
        $this->assertNotSame('Our Company (Pty) Ltd', config('platform.billing.legal_name')); // back to .env

        $p = $this->postJson(self::A.'plans', ['key' => 'team', 'name' => 'Team', 'price_monthly' => 2499, 'price_annual' => 24990, 'trial_days' => 14, 'modules' => ['sales', 'nope'], 'limits' => ['users' => 9], 'is_featured' => true])->assertSuccessful()->json();
        $this->assertSame(['sales'], $p['modules']);
        $this->assertSame(1, Plan::where('is_featured', true)->count());
        Tenant::create(['slug' => 'acme', 'name' => 'Acme', 'status' => 'cancelled', 'database' => 't_acme', 'plan_id' => $p['id']]);
        $this->deleteJson(self::A.'plans/'.$p['id'])->assertUnprocessable();

        DB::connection('central')->table('failed_jobs')->insert(['uuid' => 'u-1', 'connection' => 'database', 'queue' => 'default', 'payload' => '{"displayName":"X"}', 'exception' => "Boom\n#0", 'failed_at' => now()]);
        $this->getJson(self::A.'jobs')->assertOk()->assertJsonPath('failed.0.error', 'Boom');
        $this->postJson(self::A.'jobs', ['do' => 'retry', 'uuid' => 'u-1'])->assertOk()->assertJsonPath('pending', 1)->assertJsonCount(0, 'failed');
        $this->getJson(self::A.'health')->assertOk()->assertJsonStructure(['checks' => [['level', 'group', 'message']], 'facts', 'tasks']);
        $this->postJson(self::A.'tasks', ['task' => 'migrate:fresh'])->assertUnprocessable();
        $log = collect($this->getJson(self::A.'audit')->assertOk()->json('data'))->pluck('event');
        $this->assertTrue($log->contains('settings') && $log->contains('plan') && $log->contains('jobs'));
        $this->getJson(self::A.'search?q=acme')->assertOk()->assertJsonPath('results.0.title', 'Acme');

        // Own account.
        $this->putJson(self::A.'me/password', ['current_password' => 'no', 'password' => 'A-new-passw0rd', 'password_confirmation' => 'A-new-passw0rd'])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->putJson(self::A.'me/password', ['current_password' => 'Passw0rd-12345', 'password' => 'A-new-passw0rd', 'password_confirmation' => 'A-new-passw0rd'])->assertOk();
    }
}
