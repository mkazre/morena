<?php

namespace App\Services;

use App\Models\EmailLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Branded email (colour logo header, company footer; HTML + plain-text alternative), logged against the record it
 * relates to (lead, deal, invoice…). $body is plain text — line breaks are kept and links made clickable.
 * $extra may add 'heading', 'actionUrl', 'actionText', 'note' (see resources/views/emails/branded.blade.php), and for
 * marketing: 'optOutUrl' (footer link + List-Unsubscribe header), 'flyerPath' (image on the local disk, shown in the
 * email) and 'attachments' => [[disk path, file name], ...].
 */
class Mailer
{
    public function send(string $to, string $subject, string $body, ?Model $related = null, ?User $by = null, ?string $replyTo = null, array $extra = []): EmailLog
    {
        $log = ['user_id' => $by?->id, 'to' => $to, 'subject' => $subject, 'body' => $body,
            'related_type' => $related ? $related::class : null, 'related_id' => $related?->getKey(), 'created_at' => now()];
        $attachments = $extra['attachments'] ?? [];
        unset($extra['attachments']);
        $temps = [];
        if (isset($extra['flyerPath'])) {
            $extra['flyerFile'] = $temps[] = \App\Services\FileStore::tempCopy($extra['flyerPath']); // works for files on Bunny too
            unset($extra['flyerPath']);
        }
        try {
            Mail::send(['html' => 'emails.branded', 'text' => 'emails.branded-text'], ['body' => $body] + $extra, function ($m) use ($to, $subject, $replyTo, $by, $attachments, $extra) {
                $m->to($to)->subject($subject);
                if ($replyTo ?? $by?->email) {
                    $m->replyTo($replyTo ?? $by->email, $by?->name);
                }
                foreach ($attachments as [$path, $name]) {
                    $m->attachData(Storage::get($path), $name);
                }
                if (isset($extra['optOutUrl'])) {
                    $m->getSymfonyMessage()->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$extra['optOutUrl'].'>');
                }
            });

            return EmailLog::create($log + ['status' => 'sent']);
        } catch (Throwable $e) {
            report($e);

            return EmailLog::create($log + ['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 250)]);
        } finally {
            array_map(fn ($f) => @unlink($f), $temps);
        }
    }

    /** Replace {placeholders}; unknown ones are left blank. */
    public static function fill(string $text, array $values): string
    {
        return preg_replace_callback('/\{(\w+)\}/', fn ($m) => (string) ($values[$m[1]] ?? ''), $text);
    }
}
