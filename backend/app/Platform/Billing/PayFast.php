<?php

namespace App\Platform\Billing;

use App\Platform\Models\Payment;
use App\Platform\Models\Tenant;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * PayFast (payfast.io developer docs):
 *  - Checkout: a form posted to /eng/process. subscription_type=2 ("tokenization") makes PayFast send back a card
 *    token with the payment notification, so later invoices are charged without the customer.
 *  - ITN: PayFast posts the result to notify_url; we check the signature, ask PayFast to confirm it (/eng/query/validate)
 *    and check the amount before believing it.
 *  - Ad hoc charge: POST api.payfast.co.za/subscriptions/{token}/adhoc, signed with the merchant id, version, timestamp.
 * Signatures: MD5 of "key=urlencoded value&…&passphrase=…" (checkout/ITN: in field order; API: sorted by key).
 */
class PayFast
{
    /** Checkout fields in the order PayFast signs them. */
    private const ORDER = ['merchant_id', 'merchant_key', 'return_url', 'cancel_url', 'notify_url', 'name_first', 'name_last', 'email_address',
        'cell_number', 'm_payment_id', 'amount', 'item_name', 'item_description', 'custom_int1', 'custom_int2', 'custom_str1', 'custom_str2',
        'email_confirmation', 'confirmation_address', 'payment_method', 'subscription_type', 'billing_date', 'recurring_amount', 'frequency', 'cycles'];

    public const VALID_HOSTS = ['www.payfast.co.za', 'sandbox.payfast.co.za', 'w1w.payfast.co.za', 'w2w.payfast.co.za'];

    private function cfg(string $key): mixed
    {
        return config('platform.payfast.'.$key);
    }

    public function configured(): bool
    {
        return (bool) ($this->cfg('merchant_id') && $this->cfg('merchant_key'));
    }

    public function processUrl(): string
    {
        return 'https://'.($this->cfg('sandbox') ? 'sandbox' : 'www').'.payfast.co.za/eng/process';
    }

    public static function encode(string $v): string
    {
        return urlencode(trim($v)); // PayFast: urlencode with "+" for spaces, upper-case %XX
    }

    /** Signature over fields in the given order (empty values left out), plus the passphrase. */
    public function signature(array $fields): string
    {
        $pairs = [];
        foreach ($fields as $k => $v) {
            if ($k !== 'signature' && $v !== null && $v !== '') {
                $pairs[] = $k.'='.self::encode((string) $v);
            }
        }
        if ($p = $this->cfg('passphrase')) {
            $pairs[] = 'passphrase='.self::encode($p);
        }

        return md5(implode('&', $pairs));
    }

    /** Form fields for paying $payment on PayFast's page; $tokenize saves the card for later invoices. */
    public function checkout(Payment $payment, Tenant $tenant, string $itemName, bool $tokenize = true): array
    {
        if (! $this->configured()) {
            throw new RuntimeException('PayFast is not set up (PAYFAST_MERCHANT_ID, PAYFAST_MERCHANT_KEY, PAYFAST_PASSPHRASE).');
        }
        $central = rtrim(\App\Platform\Tenancy::link(config('platform.central_domain')), '/');
        [$first, $last] = array_pad(explode(' ', trim((string) ($tenant->data['admin_name'] ?? $tenant->name)), 2), 2, null);
        $f = [
            'merchant_id' => $this->cfg('merchant_id'), 'merchant_key' => $this->cfg('merchant_key'),
            'return_url' => $tenant->url('admin/Billing.html?paid='.$payment->reference),
            'cancel_url' => $tenant->url('admin/Billing.html?cancelled=1'),
            'notify_url' => $central.'/platform/payfast/itn',
            'name_first' => mb_substr((string) $first, 0, 100), 'name_last' => mb_substr((string) $last, 0, 100),
            'email_address' => $tenant->email,
            'm_payment_id' => $payment->reference,
            'amount' => number_format($payment->amount_cents / 100, 2, '.', ''),
            'item_name' => mb_substr($itemName, 0, 100),
            'custom_str1' => $tenant->id,
            'subscription_type' => $tokenize ? '2' : null,
        ];
        $f = array_filter(array_merge(array_flip(self::ORDER), $f), fn ($v) => ! is_int($v) && $v !== null && $v !== '');
        $f['signature'] = $this->signature($f);

        return ['url' => $this->processUrl(), 'fields' => $f];
    }

    /**
     * Is this notification really from PayFast? Signature (fields in the order received), source host, and PayFast's
     * own confirmation of the data. Returns null when valid, else the reason.
     */
    public function invalidItn(array $post, ?string $ip): ?string
    {
        if (! isset($post['signature']) || ! hash_equals($this->signature($post), (string) $post['signature'])) {
            return 'bad signature';
        }
        if ($ip && ! app()->environment(['local', 'testing'])) {
            $ips = collect(self::VALID_HOSTS)->flatMap(fn ($h) => gethostbynamel($h) ?: [])->all();
            if (! in_array($ip, $ips, true)) {
                return 'not from a PayFast server';
            }
        }
        if ($this->cfg('validate_itn')) {
            $body = collect($post)->except('signature')->map(fn ($v, $k) => $k.'='.self::encode((string) $v))->implode('&');
            $host = $this->cfg('sandbox') ? 'sandbox' : 'www';
            $r = Http::timeout(30)->withBody($body, 'application/x-www-form-urlencoded')->post("https://{$host}.payfast.co.za/eng/query/validate");
            if (trim($r->body()) !== 'VALID') {
                return 'PayFast did not confirm it';
            }
        }

        return null;
    }

    /** Charge the saved card. Returns [ok, message]; the result is also confirmed by an ITN. */
    public function charge(string $token, Payment $payment, string $itemName): array
    {
        $body = ['amount' => $payment->amount_cents, 'item_name' => mb_substr($itemName, 0, 100), 'm_payment_id' => $payment->reference];
        $headers = ['merchant-id' => (string) $this->cfg('merchant_id'), 'version' => 'v1', 'timestamp' => now()->format('Y-m-d\TH:i:sP')];
        $sign = array_merge($headers, $body);
        ksort($sign);
        $headers['signature'] = $this->signature($sign);
        $url = 'https://api.payfast.co.za/subscriptions/'.rawurlencode($token).'/adhoc'.($this->cfg('sandbox') ? '?testing=true' : '');
        $r = Http::withHeaders($headers)->asForm()->timeout(60)->post($url, $body);
        $ok = $r->successful() && (($r->json('data.response') === true) || $r->json('status') === 'success');

        return [$ok, (string) ($r->json('data.message') ?? $r->json('data.response') ?? $r->json('status') ?? ('HTTP '.$r->status()))];
    }
}
