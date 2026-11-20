<?php

namespace Tests\Feature;

use App\Platform\Billing\PayFast;
use App\Platform\Mail\PlatformMessage;
use App\Platform\Models\Invoice;
use App\Platform\Models\Payment;
use App\Platform\Models\Plan;
use App\Platform\Models\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\WithTenancy;
use Tests\TestCase;

/** PayFast billing from trial to renewals, failed charges, read-only, locked and back to active. */
class BillingLifecycleTest extends TestCase
{
    use WithTenancy;

    private bool $failCharges = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenancy();
        config(['platform.payfast' => ['merchant_id' => '10000100', 'merchant_key' => '46f0cd694581a', 'passphrase' => 'test-pass phrase', 'sandbox' => true, 'validate_itn' => true]]);
        Mail::fake();
        Http::fake(function (Request $r) {
            if (str_contains($r->url(), '/eng/query/validate')) {
                return Http::response('VALID');
            }
            if (str_contains($r->url(), '/adhoc')) {
                return $this->failCharges
                    ? Http::response(['code' => 400, 'status' => 'failed', 'data' => ['response' => false, 'message' => 'Insufficient funds']], 400)
                    : Http::response(['code' => 200, 'status' => 'success', 'data' => ['response' => true, 'message' => 'Transaction approved']]);
            }

            return Http::response('', 404);
        });
    }

    /** What PayFast would post back for a payment. */
    private function itn(Payment $p, string $status = 'COMPLETE', ?string $token = null, bool $badSignature = false)
    {
        $post = ['m_payment_id' => $p->reference, 'pf_payment_id' => (string) random_int(100000, 999999), 'payment_status' => $status,
            'item_name' => 'Plan', 'amount_gross' => number_format($p->amount_cents / 100, 2, '.', ''), 'amount_fee' => '-10.00',
            'amount_net' => number_format($p->amount_cents / 100 - 10, 2, '.', ''), 'custom_str1' => $p->tenant_id, 'merchant_id' => '10000100'];
        if ($token) {
            $post['token'] = $token;
        }
        $post['signature'] = $badSignature ? md5('nope') : app(PayFast::class)->signature($post);

        return $this->post('http://crm.test/platform/payfast/itn', $post);
    }

    private function bill(): void
    {
        Artisan::call('billing:run');
    }

    private function fresh(Tenant $t): Tenant
    {
        return Tenant::find($t->id);
    }

    public function test_trial_to_paid_renewals_failures_suspension_lock_and_reactivation(): void
    {
        $acme = $this->agency('acme', 'Acme Homes', 'starter');
        $trialEnd = now()->addDays(4)->setTime(9, 0);
        $acme->update(['trial_ends_at' => $trialEnd]);
        $token = $this->adminToken($acme);

        // Reminder 4 days before; only once however often the job runs.
        $this->bill();
        $this->bill();
        $this->assertSame(1, Mail::sent(PlatformMessage::class, fn ($m) => str_contains($m->subjectLine, 'trial ends'))->count());
        Mail::assertSent(PlatformMessage::class, fn ($m) => str_contains($m->subjectLine, 'trial ends in 4 days') && $m->hasTo('boss@acme.test'));

        // Trial over → first invoice (R 1 499 incl. VAT), payment due, "Pay now" link.
        $this->travelTo($trialEnd->copy()->addHour());
        $this->bill();
        $acme = $this->fresh($acme);
        $this->assertSame('past_due', $acme->status);
        $inv = Invoice::sole();
        $this->assertSame(149900, $inv->total_cents);
        $this->assertSame(19552, $inv->vat_cents);
        Mail::assertSent(PlatformMessage::class, fn ($m) => str_contains($m->subjectLine, $inv->number) && str_contains($m->actionUrl, '/platform/pay/'.$inv->id));

        // The admin pays from Billing: a signed PayFast tokenization form.
        $this->as($acme, $token, 'GET', 'billing')->assertOk()->assertJsonPath('open_invoice.number', $inv->number)->assertJsonPath('plans.0.key', 'starter');
        $form = $this->as($acme, $token, 'POST', 'billing/checkout')->assertOk()->json();
        $this->assertSame('https://sandbox.payfast.co.za/eng/process', $form['url']);
        $this->assertSame('1499.00', $form['fields']['amount']);
        $this->assertSame('2', $form['fields']['subscription_type']);
        $this->assertSame('https://crm.test/platform/payfast/itn', $form['fields']['notify_url']);
        $this->assertSame(app(PayFast::class)->signature($form['fields']), $form['fields']['signature']);
        $checkout = Payment::where('reference', $form['fields']['m_payment_id'])->sole();

        // Forged notification: ignored.
        $this->itn($checkout, 'COMPLETE', 'evil', badSignature: true)->assertStatus(400);
        $this->assertSame('open', $inv->fresh()->status);

        // Real one: paid, card saved, active until a month after the trial.
        $this->itn($checkout, 'COMPLETE', 'tok-abc-123')->assertOk();
        $acme = $this->fresh($acme);
        $this->assertSame('active', $acme->status);
        $this->assertSame('paid', $inv->fresh()->status);
        $this->assertSame('tok-abc-123', $acme->payfast_token);
        $this->assertStringNotContainsString('tok-abc-123', (string) \DB::connection('central')->table('tenants')->value('payfast_token'));
        $this->assertTrue($acme->next_billing_at->isSameDay($trialEnd->copy()->addMonth())); // periods run whole days
        Mail::assertSent(PlatformMessage::class, fn ($m) => str_contains($m->subjectLine, 'Receipt'));
        $this->itn($checkout, 'COMPLETE', 'tok-abc-123')->assertOk(); // PayFast retries: no double effect
        $this->assertSame(1, Invoice::where('status', 'paid')->count());

        // Renewal: charged to the saved card; the ITN confirms it.
        $this->travelTo($acme->next_billing_at->copy()->addHour());
        $this->bill();
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'api.payfast.co.za/subscriptions/tok-abc-123/adhoc?testing=true')
            && $r->hasHeader('merchant-id', '10000100') && $r->hasHeader('version', 'v1') && $r['amount'] == 149900);
        $card = Payment::where('method', 'card')->latest('id')->first();
        $this->assertSame('pending', $card->status);
        $this->itn($card)->assertOk();
        $acme = $this->fresh($acme);
        $this->assertSame('active', $acme->status);
        $this->assertSame(2, Invoice::where('status', 'paid')->count());

        // Next renewal: the card is declined → retries on days 1, 3, 5 → read-only on day 7 → locked on day 21.
        $this->failCharges = true;
        $due = $acme->next_billing_at->copy()->addHour();
        $this->travelTo($due);
        $this->bill();
        $this->assertSame('past_due', $this->fresh($acme)->status);
        Mail::assertSent(PlatformMessage::class, fn ($m) => str_contains($m->subjectLine, 'Payment failed'));
        foreach ([1, 2, 3, 4, 5, 6] as $day) {
            $this->travelTo($due->copy()->addDays($day));
            $this->bill();
        }
        $this->assertSame(1 + 1 + 3, Payment::where('method', 'card')->count()); // first renewal + failed renewal + 3 retries
        $this->assertSame('past_due', $this->fresh($acme)->status);
        $this->travelTo($due->copy()->addDays(7));
        $this->bill();
        $this->assertSame('suspended', $this->fresh($acme)->status);
        $this->as($acme, $token, 'POST', 'leads', ['name' => 'X', 'source' => 'website'])->assertStatus(402);
        $this->as($acme, $token, 'GET', 'billing')->assertOk();

        $this->travelTo($due->copy()->addDays(21));
        $this->bill();
        $this->assertSame('locked', $this->fresh($acme)->status);
        $payUrl = $this->as($acme, $token, 'GET', 'auth/me')->assertForbidden()->json('pay_url');
        $this->assertStringStartsWith('https://crm.test/platform/pay/', $payUrl);

        // The emailed / on-screen link opens PayFast; once paid, everything is open again.
        $page = $this->get(str_replace('https://', 'http://', $payUrl))->assertOk()->assertSee('sandbox.payfast.co.za/eng/process', false)->getContent();
        preg_match('/name="m_payment_id" value="([^"]+)"/', $page, $m);
        $this->itn(Payment::where('reference', $m[1])->sole(), 'COMPLETE', 'tok-new-card')->assertOk();
        $acme = $this->fresh($acme);
        $this->assertSame('active', $acme->status);
        $this->assertSame('tok-new-card', $acme->payfast_token);
        $this->as($acme, $token, 'POST', 'leads', ['name' => 'Back in business', 'source' => 'website'])->assertCreated();
        // Tampered or unsigned pay links don't work.
        $this->get('http://crm.test/platform/pay/'.Invoice::latest('id')->value('id'))->assertForbidden();
    }

    public function test_upgrade_mid_period_charges_the_difference_and_downgrades_must_fit(): void
    {
        $acme = $this->agency('acme', 'Acme Homes', 'growth');
        $token = $this->adminToken($acme);
        $acme->update(['status' => 'active', 'payfast_token' => 'tok-1', 'current_period_end' => now()->addDays(15), 'next_billing_at' => now()->addDays(15)]);

        $out = $this->as($acme, $token, 'POST', 'billing/plan', ['plan' => 'pro', 'cycle' => 'monthly'])->assertOk()->json();
        $this->assertSame('pro', $this->fresh($acme)->plan->key);
        $this->assertGreaterThan(2000, $out['invoice']['total']); // ~half of (8 999 − 3 999)
        $this->assertLessThan(2600, $out['invoice']['total']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/subscriptions/tok-1/adhoc'));

        // Starter allows 1 branch: can't move down while using 2.
        \App\Platform\Tenancy::class;
        app(\App\Platform\Tenancy::class)->run($this->fresh($acme), fn () => \App\Models\Branch::insert([['name' => 'A'], ['name' => 'B']]));
        $this->as($acme, $token, 'POST', 'billing/plan', ['plan' => 'starter', 'cycle' => 'monthly'])->assertStatus(422);
        $this->as($acme, $token, 'POST', 'billing/plan', ['plan' => 'enterprise', 'cycle' => 'monthly'])->assertUnprocessable(); // not public
        $this->assertSame(1, Plan::where('key', 'enterprise')->count());
    }
}
