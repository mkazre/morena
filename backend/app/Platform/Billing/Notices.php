<?php

namespace App\Platform\Billing;

use App\Platform\Mail\PlatformMessage;
use App\Platform\Models\Invoice;
use App\Platform\Models\Tenant;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Billing emails to the agency's billing contact (from the platform, in the platform's own brand). */
class Notices
{
    /** Run $send only once per key per agency (the daily job may run more than once a day). */
    public function once(Tenant $t, string $key, callable $send): void
    {
        if ($t->events()->where('type', 'notice.'.$key)->exists()) {
            return;
        }
        $send();
        $t->log('notice.'.$key);
    }

    private function send(Tenant $t, string $subject, string $heading, array $lines, ?string $url = null, ?string $button = null): void
    {
        if (! $t->email) {
            return;
        }
        try {
            Mail::to($t->email)->send(new PlatformMessage($subject, $heading, $lines, $url, $button));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function rand(int $cents): string
    {
        return 'R '.number_format($cents / 100, 2, '.', ' ');
    }

    public function trialEnding(Tenant $t, int $days): void
    {
        $plan = $t->plan?->name ?? 'your';
        $this->send($t, "Your free trial ends in {$days} day".($days === 1 ? '' : 's'), 'Your trial is almost over', [
            "Your free trial of {$t->host()} ends on ".$t->trial_ends_at->format('j F Y').'.',
            "To keep going on the {$plan} plan, pay the first invoice when it arrives — your card is then saved for the next months, and nothing else changes.",
            'Your data stays exactly as it is.',
        ], $t->url('admin/Billing.html'), 'Open billing');
    }

    public function paymentDue(Tenant $t, Invoice $inv, string $payUrl): void
    {
        $this->send($t, 'Invoice '.$inv->number.' — '.self::rand($inv->total_cents), 'Your invoice is ready', [
            "Invoice {$inv->number} for {$t->name} is due: ".self::rand($inv->total_cents).' (incl. VAT).',
            'Pay securely with PayFast. Your card is saved for future invoices so you never have to do this again.',
        ], $payUrl, 'Pay now');
    }

    public function paymentFailed(Tenant $t, Invoice $inv, string $payUrl, string $why): void
    {
        $this->send($t, 'Payment failed — invoice '.$inv->number, 'We couldn’t take your payment', [
            "We tried to charge your card for invoice {$inv->number} (".self::rand($inv->total_cents).') but it didn’t go through ('.$why.').',
            'We’ll try again in a few days. To avoid any interruption, pay now with the same or another card.',
            'If it stays unpaid for '.config('platform.billing.suspend_after_days').' days, the workspace becomes read-only until it is paid.',
        ], $payUrl, 'Pay now');
    }

    public function statusChanged(Tenant $t, string $status, Invoice $inv, string $payUrl): void
    {
        [$subject, $line] = match ($status) {
            'suspended' => ['Your workspace is now read-only', 'Because invoice '.$inv->number.' is overdue, '.$t->host().' is read-only: your team can still see everything but can’t save changes.'],
            'locked' => ['Your workspace is locked', 'Invoice '.$inv->number.' is still unpaid, so '.$t->host().' is now locked. Your data is safe.'],
            'cancelled' => ['Your account has been cancelled', 'Invoice '.$inv->number.' was not paid, so the account was cancelled. Contact us within 30 days for a copy of your data.'],
            default => ['Account update', 'Your account status is now '.$status.'.'],
        };
        $this->send($t, $subject, $subject, [$line, 'Pay '.self::rand($inv->total_cents).' and everything is unlocked immediately.'], $status === 'cancelled' ? null : $payUrl, 'Pay now');
    }

    public function cancelled(Tenant $t): void
    {
        $this->send($t, 'Your subscription has ended', 'Sorry to see you go', ['Your subscription for '.$t->host().' ended, as you asked.',
            'Contact us within 30 days if you would like a copy of your data or to come back.']);
    }

    public function receipt(Tenant $t, Invoice $inv): void
    {
        $this->send($t, 'Receipt — invoice '.$inv->number, 'Thank you — payment received', [
            'We received '.self::rand($inv->total_cents).' for invoice '.$inv->number.'.',
            $t->current_period_end ? 'You’re paid up until '.$t->current_period_end->format('j F Y').'.' : 'Your account is up to date.',
        ], $t->url('admin/Billing.html'), 'View invoices');
    }
}
