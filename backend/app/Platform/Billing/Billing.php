<?php

namespace App\Platform\Billing;

use App\Platform\Models\Invoice;
use App\Platform\Models\Payment;
use App\Platform\Models\Plan;
use App\Platform\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/**
 * The subscription life cycle, run daily (billing:run) and on every PayFast notification:
 *   trialing → (trial ends) invoice → active … renewals charged to the saved card …
 *   payment fails → past_due (card retried on days 1, 3, 5; "Pay now" emails) → suspended (read-only, day 7)
 *   → locked (day 21) → cancelled (day 60). Any successful payment → active again, at once.
 */
class Billing
{
    public function __construct(private PayFast $payfast, private Notices $notices) {}

    private function cfg(string $k): mixed
    {
        return config('platform.billing.'.$k);
    }

    // ---- daily run ------------------------------------------------------------------------------

    public function run(Tenant $t, ?Carbon $now = null): void
    {
        $now ??= now();
        match ($t->status) {
            'trialing' => $this->trial($t, $now),
            'active' => $this->renew($t, $now),
            'past_due', 'suspended', 'locked' => $this->dunning($t, $now),
            default => null,
        };
    }

    private function trial(Tenant $t, Carbon $now): void
    {
        $ends = $t->trial_ends_at;
        if (! $ends) {
            return;
        }
        $daysLeft = (int) $now->copy()->startOfDay()->diffInDays($ends->copy()->startOfDay(), false);
        if ($daysLeft > 0 && in_array($daysLeft, $this->cfg('trial_reminder_days'), true)) {
            $this->notices->once($t, 'trial_reminder_'.$daysLeft, fn () => $this->notices->trialEnding($t, $daysLeft));
        }
        if ($now->lt($ends)) {
            return;
        }
        // Trial over: first invoice; with a saved card it is charged now, otherwise the agency pays from the link.
        $invoice = $this->openPeriodInvoice($t) ?? $this->invoiceForPeriod($t, $ends);
        $t->update(['status' => 'past_due', 'past_due_since' => $now]);
        $t->log('trial_ended', 'Trial ended — invoice '.$invoice->number);
        $t->payfast_token ? $this->chargeCard($t, $invoice) : $this->notices->paymentDue($t, $invoice, $this->payLink($invoice));
    }

    private function renew(Tenant $t, Carbon $now): void
    {
        if (! $t->next_billing_at || $now->lt($t->next_billing_at)) {
            return;
        }
        if ($t->cancel_at_period_end) {
            $t->update(['status' => 'cancelled']);
            $t->log('cancelled', 'Cancelled at the end of the paid period, as asked');
            $this->notices->cancelled($t);

            return;
        }
        $invoice = $this->openPeriodInvoice($t) ?? $this->invoiceForPeriod($t, $t->next_billing_at);
        $t->update(['status' => 'past_due', 'past_due_since' => $now]);
        $t->payfast_token ? $this->chargeCard($t, $invoice) : $this->notices->paymentDue($t, $invoice, $this->payLink($invoice));
    }

    private function dunning(Tenant $t, Carbon $now): void
    {
        $since = $t->past_due_since ?? $now;
        $days = (int) $since->copy()->startOfDay()->diffInDays($now->copy()->startOfDay());
        $invoice = $this->openInvoice($t);
        if (! $invoice) { // nothing owed after all
            $t->update(['status' => 'active', 'past_due_since' => null]);

            return;
        }
        if (in_array($days, $this->cfg('retry_days'), true)) {
            $this->notices->once($t, 'retry_'.$invoice->id.'_'.$days, function () use ($t, $invoice) {
                if ($t->payfast_token) {
                    $this->chargeCard($t, $invoice);
                } else {
                    $this->notices->paymentDue($t, $invoice, $this->payLink($invoice));
                }
            });
        }
        $next = match (true) {
            $days >= $this->cfg('cancel_after_days') => 'cancelled',
            $days >= $this->cfg('lock_after_days') => 'locked',
            $days >= $this->cfg('suspend_after_days') => 'suspended',
            default => $t->status,
        };
        if ($next !== $t->status) {
            $t->update(['status' => $next]);
            $t->log('status.'.$next, ucfirst($next).' — invoice '.$invoice->number.' unpaid for '.$days.' days');
            $this->notices->statusChanged($t, $next, $invoice, $this->payLink($invoice));
        }
    }

    // ---- invoices & payments ----------------------------------------------------------------

    public function openInvoice(Tenant $t): ?Invoice
    {
        return Invoice::where('tenant_id', $t->id)->where('status', 'open')->oldest()->first();
    }

    /** An unpaid invoice for the subscription itself (not an extra one made by hand). */
    private function openPeriodInvoice(Tenant $t): ?Invoice
    {
        return Invoice::where('tenant_id', $t->id)->where('status', 'open')->whereNotNull('period_start')->oldest()->first();
    }

    /** Invoice for the plan period starting at $start (monthly or annual), less any credit. */
    public function invoiceForPeriod(Tenant $t, Carbon $start): Invoice
    {
        $plan = $t->plan ?? Plan::where('key', 'starter')->firstOrFail();
        $end = $t->billing_cycle === 'annual' ? $start->copy()->addYear() : $start->copy()->addMonth();
        $lines = [['label' => $plan->name.' plan — '.($t->billing_cycle === 'annual' ? 'annual' : 'monthly').' ('.$start->format('j M Y').' – '.$end->copy()->subDay()->format('j M Y').')', 'cents' => $t->custom_price_cents ?? $plan->price($t->billing_cycle)]];
        foreach ($this->addonLines($t) as $line) {
            $lines[] = $line;
        }

        return $this->createInvoice($t, $plan, $lines, $start, $end, $plan->name.' plan');
    }

    /** Add-ons priced per month (×12 on annual). */
    public const ADDON_PRICES = ['users' => 149, 'storage_gb' => 2, 'insight_reports' => 15]; // rand incl. VAT per unit per month

    private function addonLines(Tenant $t): array
    {
        $lines = [];
        foreach ((array) $t->addons as $k => $qty) {
            if ($qty > 0 && isset(self::ADDON_PRICES[$k])) {
                $label = \App\Platform\Models\Plan::LIMITS[$k] ?? $k;
                $lines[] = ['label' => "Add-on: {$qty} × ".strtolower($label), 'cents' => (int) ($qty * self::ADDON_PRICES[$k] * 100 * ($t->billing_cycle === 'annual' ? 12 : 1))];
            }
        }

        return $lines;
    }

    public function createInvoice(Tenant $t, ?Plan $plan, array $lines, ?Carbon $start, ?Carbon $end, string $description): Invoice
    {
        return DB::connection('central')->transaction(function () use ($t, $plan, $lines, $start, $end, $description) {
            $total = array_sum(array_column($lines, 'cents'));
            if ($t->credit_cents > 0 && $total > 0) {
                $use = min($t->credit_cents, $total);
                $lines[] = ['label' => 'Credit from plan change', 'cents' => -$use];
                $total -= $use;
                $t->decrement('credit_cents', $use);
            }
            $vat = (int) round($total * $this->cfg('vat_rate') / (100 + $this->cfg('vat_rate')));
            $inv = Invoice::create(['number' => Invoice::nextNumber(), 'tenant_id' => $t->id, 'plan_id' => $plan?->id, 'description' => $description,
                'lines' => $lines, 'period_start' => $start, 'period_end' => $end, 'total_cents' => $total, 'vat_cents' => $vat,
                'status' => $total > 0 ? 'open' : 'paid', 'due_at' => now(), 'paid_at' => $total > 0 ? null : now()]);
            $t->log('invoice', 'Invoice '.$inv->number.' — R '.number_format($total / 100, 2));

            return $inv;
        });
    }

    public function newPayment(Tenant $t, Invoice $invoice, string $method): Payment
    {
        return Payment::create(['tenant_id' => $t->id, 'invoice_id' => $invoice->id, 'reference' => 'P'.strtoupper(Str::random(12)),
            'method' => $method, 'amount_cents' => $invoice->total_cents, 'status' => 'pending']);
    }

    public function chargeCard(Tenant $t, Invoice $invoice): Payment
    {
        $payment = $this->newPayment($t, $invoice, 'card');
        try {
            [$ok, $message] = $this->payfast->charge($t->payfast_token, $payment, config('platform.product_name').' '.$invoice->number);
        } catch (Throwable $e) {
            report($e);
            [$ok, $message] = [false, 'Could not reach PayFast'];
        }
        $payment->update(['status' => $ok ? 'pending' : 'failed', 'message' => mb_substr($message, 0, 250)]);
        $t->log($ok ? 'charge.sent' : 'charge.failed', ($ok ? 'Card charged for ' : 'Card charge failed for ').$invoice->number.($ok ? '' : ': '.$message));
        if (! $ok) {
            $this->notices->paymentFailed($t, $invoice, $this->payLink($invoice), $message);
        }

        return $payment;
    }

    /** Public, signed link that opens PayFast for this invoice (works even when the workspace is locked). */
    public function payLink(Invoice $invoice): string
    {
        return rtrim(\App\Platform\Tenancy::link(config('platform.central_domain')), '/').URL::signedRoute('platform.pay', ['invoice' => $invoice->id], now()->addDays(90), false);
    }

    /** PayFast form for an invoice (checkout saves the card for the next renewals). */
    public function checkoutFor(Tenant $t, Invoice $invoice): array
    {
        return $this->payfast->checkout($this->newPayment($t, $invoice, 'checkout'), $t, config('platform.product_name').' '.$invoice->number);
    }

    // ---- PayFast notification ---------------------------------------------------------------

    /** Apply a verified ITN. Returns what happened, for the log. */
    public function itn(array $post): string
    {
        $payment = Payment::where('reference', $post['m_payment_id'] ?? '')->first();
        if (! $payment) {
            return 'unknown payment';
        }
        $t = $payment->tenant;
        $status = strtoupper((string) ($post['payment_status'] ?? ''));
        if ($payment->status === 'complete') {
            return 'already complete';
        }
        $gross = (int) round(((float) ($post['amount_gross'] ?? 0)) * 100);
        if ($status === 'COMPLETE' && abs($gross - $payment->amount_cents) > 1) {
            $payment->update(['status' => 'failed', 'message' => 'Amount mismatch', 'raw' => $post]);
            $t->log('itn.mismatch', 'Paid amount '.$gross.' ≠ '.$payment->amount_cents);

            return 'amount mismatch';
        }
        $payment->update(['pf_payment_id' => $post['pf_payment_id'] ?? null, 'raw' => $post,
            'status' => match ($status) { 'COMPLETE' => 'complete', 'CANCELLED' => 'cancelled', default => 'failed' }]);
        if (! empty($post['token'])) {
            $t->update(['payfast_token' => $post['token'], 'card_hint' => 'Card saved '.now()->format('j M Y')]);
        }
        if ($status !== 'COMPLETE') {
            $t->log('payment.'.strtolower($status ?: 'failed'), 'PayFast: '.$status.' for '.$payment->invoice?->number);
            if ($payment->invoice && $payment->method === 'card') {
                $this->notices->paymentFailed($t, $payment->invoice, $this->payLink($payment->invoice), $status);
            }

            return 'not complete';
        }
        $this->paid($payment->invoice, $t);

        return 'paid';
    }

    public function paid(Invoice $invoice, Tenant $t): void
    {
        $invoice->update(['status' => 'paid', 'paid_at' => now()]);
        $start = $invoice->period_start ? Carbon::parse($invoice->period_start) : now();
        $end = $invoice->period_end ? Carbon::parse($invoice->period_end) : null;
        $reopened = in_array($t->status, ['past_due', 'suspended', 'locked', 'trialing'], true);
        if ($end) {
            $t->update(['current_period_end' => $end, 'next_billing_at' => $end, 'trial_ends_at' => $t->status === 'trialing' ? $start : $t->trial_ends_at]);
        }
        // An extra invoice (training, an upgrade …) pays for no period: the trial and the paid-until date stay as they are.
        $stays = ! $end && $t->status === 'trialing';
        $owing = (bool) $this->openInvoice($t);
        $t->update(['status' => $owing || $stays ? $t->status : 'active', 'past_due_since' => $owing ? $t->past_due_since : null]);
        $t->log('paid', 'Invoice '.$invoice->number.' paid'.($reopened ? ' — workspace fully open again' : ''));
        $this->notices->receipt($t->fresh(), $invoice);
    }

    // ---- changes by the agency ----------------------------------------------------------------

    /**
     * Change plan or cycle now, pro rata: unused days of the current period are credited, the new plan is charged for
     * the rest of the period (annual ↔ monthly starts a new period today).
     */
    public function changePlan(Tenant $t, Plan $plan, string $cycle, int|false|null $custom = false): ?Invoice
    {
        $old = $t->plan;
        $now = now();
        $oldPrice = $t->priceCents();
        // false = not given: keep their own price on the same package and cycle, else go back to the package's price.
        if ($custom === false) {
            $custom = $old && $plan->is($old) && $cycle === $t->billing_cycle ? $t->custom_price_cents : null;
        }
        $newPrice = $custom ?? $plan->price($cycle);
        if ($t->status === 'trialing' || ! $t->current_period_end || ! $old) {
            $t->update(['plan_id' => $plan->id, 'billing_cycle' => $cycle, 'custom_price_cents' => $custom]);
            $t->log('plan', 'Plan set to '.$plan->name.' ('.$cycle.')');

            return null;
        }
        $periodStart = $t->billing_cycle === 'annual' ? $t->current_period_end->copy()->subYear() : $t->current_period_end->copy()->subMonth();
        $total = max(1, $periodStart->diffInSeconds($t->current_period_end));
        $left = max(0, $now->diffInSeconds($t->current_period_end, false)) / $total;
        $credit = (int) round($oldPrice * $left);
        if ($cycle !== $t->billing_cycle) { // new period from today
            $t->update(['plan_id' => $plan->id, 'billing_cycle' => $cycle, 'custom_price_cents' => $custom, 'credit_cents' => $t->credit_cents + $credit]);
            $inv = $this->invoiceForPeriod($t->fresh(), $now);
        } else {
            $charge = (int) round($newPrice * $left);
            $t->update(['plan_id' => $plan->id, 'custom_price_cents' => $custom]);
            if ($charge - $credit > 0) {
                $inv = $this->createInvoice($t, $plan, [['label' => $plan->name.' for the rest of this period', 'cents' => $charge], ['label' => 'Unused '.$old->name, 'cents' => -$credit]],
                    null, null, 'Upgrade to '.$plan->name);
            } else {
                $t->increment('credit_cents', $credit - $charge);
                $inv = null;
            }
        }
        $t->log('plan', 'Plan changed from '.$old->name.' to '.$plan->name.' ('.$cycle.')');
        if ($inv && $inv->status === 'open' && $t->payfast_token) {
            $this->chargeCard($t, $inv);
        }

        return $inv;
    }
}
