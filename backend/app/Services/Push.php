<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Phone notifications through Expo's push service (https://exp.host/--/api/v2/push/send, 100 per request).
 * Messages are collected during a request and sent after the answer has gone out, so saving never waits on it;
 * in scheduled jobs they are sent straight away. Phones that uninstalled the app are forgotten.
 */
class Push
{
    private array $pending = [];

    private bool $hooked = false;

    public function queue(int $userId, string $title, ?string $body = null, ?string $webUrl = null): void
    {
        $this->pending[] = [$userId, $title, $body, self::appRoute($webUrl)];
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            $this->flush();
        } elseif (! $this->hooked) {
            $this->hooked = true;
            app()->terminating(fn () => $this->flush());
        }
    }

    /** Web page → the matching app screen. */
    public static function appRoute(?string $url): string
    {
        if ($url && preg_match('#DealDetail\.html\?id=(\d+)#', $url, $m)) {
            return '/deal/'.$m[1];
        }
        if ($url && preg_match('#/(work/Tasks|portal/MyLeads|sales/Leads)\.html#', $url, $m)) {
            return str_contains($m[1], 'Tasks') ? '/tasks' : '/leads';
        }
        if ($url && str_contains($url, 'Calendar.html')) {
            return '/calendar';
        }

        return '/notifications';
    }

    public function flush(): int
    {
        $items = $this->pending;
        $this->pending = [];
        $this->hooked = false;
        if (! $items) {
            return 0;
        }
        $tokens = DB::table('push_tokens')->whereIn('user_id', array_unique(array_column($items, 0)))->get()->groupBy('user_id');
        $messages = [];
        foreach ($items as [$userId, $title, $body, $route]) {
            foreach ($tokens->get($userId, collect()) as $t) {
                $messages[] = ['to' => $t->token, 'title' => mb_substr($title, 0, 120), 'body' => $body ? mb_substr($body, 0, 240) : null,
                    'sound' => 'default', 'data' => ['url' => $route], 'channelId' => 'default'];
            }
        }
        $sent = 0;
        foreach (array_chunk($messages, 100) as $chunk) {
            try {
                $r = Http::acceptJson()->timeout(15)->post('https://exp.host/--/api/v2/push/send', $chunk);
                foreach ((array) $r->json('data') as $i => $ticket) {
                    if (($ticket['details']['error'] ?? null) === 'DeviceNotRegistered') {
                        DB::table('push_tokens')->where('token', $chunk[$i]['to'])->delete();
                    }
                }
                $sent += count($chunk);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $sent;
    }
}
