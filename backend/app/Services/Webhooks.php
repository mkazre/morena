<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Outgoing webhooks. Events are collected during a request and posted after the answer has gone out (scheduled jobs:
 * straight away). Each POST carries JSON {id, event, created_at, data} and the headers
 *   X-Webhook-Event, X-Webhook-Id, X-Webhook-Timestamp, X-Webhook-Signature: sha256=HMAC(timestamp.body, secret)
 * A webhook that fails 10 times in a row is switched off (the admin sees why).
 */
class Webhooks
{
    public const EVENTS = [
        'lead.created' => 'New lead', 'lead.assigned' => 'Lead assigned to an agent', 'deal.created' => 'New deal',
        'deal.stage_changed' => 'Deal moved to another stage', 'deal.closed' => 'Deal registered / won', 'listing.created' => 'New listing',
        'listing.updated' => 'Listing changed (price, status…)',
    ];

    private array $pending = [];

    private bool $hooked = false;

    public function dispatch(string $event, array $data): void
    {
        if (! isset(self::EVENTS[$event])) {
            return;
        }
        try {
            $hooks = DB::table('webhooks')->where('active', true)->get()->filter(fn ($h) => in_array($event, json_decode($h->events, true) ?: [], true));
        } catch (Throwable) {
            return; // table not there yet (mid-deploy)
        }
        foreach ($hooks as $h) {
            $this->pending[] = [$h, $event, $data];
        }
        if (! $this->pending) {
            return;
        }
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            $this->flush();
        } elseif (! $this->hooked) {
            $this->hooked = true;
            app()->terminating(fn () => $this->flush());
        }
    }

    public function flush(): int
    {
        [$items, $this->pending, $this->hooked] = [$this->pending, [], false];
        $sent = 0;
        foreach ($items as [$h, $event, $data]) {
            $sent += $this->send($h, $event, $data) ? 1 : 0;
        }

        return $sent;
    }

    /** POST one event; returns whether the receiver answered 2xx. */
    public function send(object $hook, string $event, array $data): bool
    {
        $body = json_encode(['id' => (string) Str::uuid(), 'event' => $event, 'created_at' => now()->toIso8601String(), 'data' => $data], JSON_UNESCAPED_SLASHES);
        $ts = (string) now()->timestamp;
        $secret = decrypt($hook->secret);
        try {
            $r = Http::timeout(8)->withHeaders([
                'X-Webhook-Event' => $event, 'X-Webhook-Id' => (string) $hook->id, 'X-Webhook-Timestamp' => $ts,
                'X-Webhook-Signature' => 'sha256='.hash_hmac('sha256', $ts.'.'.$body, $secret), 'User-Agent' => config('platform.product_name', 'CRM').' webhooks',
            ])->withBody($body, 'application/json')->post($hook->url);
            $ok = $r->successful();
            $status = $r->status();
        } catch (Throwable) {
            [$ok, $status] = [false, 0];
        }
        $failures = $ok ? 0 : $hook->failures + 1;
        DB::table('webhooks')->where('id', $hook->id)->update(['last_status' => $status, 'last_sent_at' => now(), 'failures' => $failures,
            'active' => $failures < 10, 'updated_at' => now()]);

        return $ok;
    }

    /** Safe outbound target: http(s) on a public host (no internal addresses). */
    public static function urlProblem(string $url): ?string
    {
        $p = parse_url($url);
        if (! in_array($p['scheme'] ?? '', ['https', 'http'], true) || empty($p['host'])) {
            return 'Use a full http(s):// address.';
        }
        if (app()->isProduction() && ($p['scheme'] ?? '') !== 'https') {
            return 'Use an https:// address.';
        }
        $host = strtolower($p['host']);
        if (in_array($host, ['localhost', '127.0.0.1', '0.0.0.0', '::1'], true) || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return 'That address is not reachable from the internet.';
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (app()->isProduction() ? (gethostbynamel($host) ?: []) : []);
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return 'That address points to a private network.';
            }
        }

        return null;
    }
}
