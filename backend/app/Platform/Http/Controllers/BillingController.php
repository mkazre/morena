<?php

namespace App\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Billing\Billing;
use App\Platform\Entitlements;
use App\Platform\Models\Invoice;
use App\Platform\Models\Plan;
use App\Platform\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Settings → Billing inside an agency workspace (admins): plan, invoices, pay, change plan, cancel. */
class BillingController extends Controller
{
    public function __construct(private Tenancy $tenancy, private Billing $billing) {}

    private function tenant()
    {
        $t = Tenancy::enabled() ? $this->tenancy->current() : null;
        abort_unless($t, 404, 'Billing is only available on the platform.');

        return $t;
    }

    public function show(Entitlements $ent)
    {
        $t = $this->tenant();

        return [
            'summary' => $ent->summary(),
            'status' => $t->status, 'trial_ends_at' => $t->trial_ends_at?->toIso8601String(), 'paid_until' => $t->current_period_end?->toIso8601String(),
            'next_billing_at' => $t->next_billing_at?->toIso8601String(), 'cancel_at_period_end' => (bool) $t->cancel_at_period_end,
            'card' => $t->payfast_token ? ($t->card_hint ?: 'Card saved') : null, 'credit' => $t->credit_cents / 100, 'billing_email' => $t->email,
            'invoices' => Invoice::where('tenant_id', $t->id)->latest('id')->limit(36)->get()->map->toApi(),
            'open_invoice' => $this->billing->openInvoice($t)?->toApi(),
            'plans' => Plan::where('is_public', true)->orderBy('sort')->get()->map->toPublic(),
            'addon_prices' => Billing::ADDON_PRICES, 'addons' => (object) ($t->addons ?? []),
        ];
    }

    /** POST /billing/checkout — PayFast form for the open invoice; during the trial, starts the paid plan now. */
    public function checkout()
    {
        $t = $this->tenant();
        $invoice = $this->billing->openInvoice($t);
        if (! $invoice && $t->status === 'trialing') {
            $invoice = $this->billing->invoiceForPeriod($t, now());
        }
        abort_unless($invoice, 422, 'Nothing to pay right now.');

        return $this->billing->checkoutFor($t, $invoice);
    }

    /** POST /billing/plan — change plan, cycle or add-ons (pro rata). */
    public function plan(Request $request)
    {
        $t = $this->tenant();
        $d = $request->validate(['plan' => ['required', Rule::exists('central.plans', 'key')->where('is_public', true)], 'cycle' => ['required', Rule::in(['monthly', 'annual'])],
            'addons' => ['sometimes', 'array'], 'addons.users' => ['integer', 'between:0,500'], 'addons.storage_gb' => ['integer', 'between:0,5000'], 'addons.insight_reports' => ['integer', 'between:0,5000']]);
        $plan = Plan::where('key', $d['plan'])->first();
        if (isset($d['addons'])) {
            $t->update(['addons' => array_filter($d['addons'])]);
        }
        // Moving down: everything in use must fit the smaller plan.
        foreach (Plan::LIMITS as $k => $label) {
            $limit = $plan->limits[$k] ?? null;
            if ($limit !== null) {
                $limit += (int) ($t->addons[$k] ?? 0);
                $used = app(Entitlements::class)->usage($k);
                abort_if($used > $limit, 422, "The {$plan->name} plan allows {$limit} ".strtolower($label)." and you use {$used}. Reduce it first, or add more.");
            }
        }
        $inv = $this->billing->changePlan($t, $plan, $d['cycle']);

        return ['ok' => true, 'invoice' => $inv?->toApi(), 'message' => $inv && $inv->status === 'open'
            ? ($t->payfast_token ? 'Plan changed — your card is being charged for the difference.' : 'Plan changed — pay the new invoice to finish.')
            : 'Plan changed.'];
    }

    public function cancel(Request $request)
    {
        $t = $this->tenant();
        $undo = $request->boolean('undo');
        $t->update(['cancel_at_period_end' => $undo ? null : now()]);
        $t->log($undo ? 'cancel.undone' : 'cancel.requested', $undo ? 'Cancellation withdrawn' : 'Cancel at the end of the paid period, by '.$request->user()->email);

        return ['ok' => true];
    }

    /** GET /billing/invoices/{id} — printable tax invoice. */
    public function invoice(int $id)
    {
        $t = $this->tenant();
        $invoice = Invoice::where('tenant_id', $t->id)->findOrFail($id);

        return response()->view('platform.invoice', ['invoice' => $invoice, 'tenant' => $t]);
    }
}
