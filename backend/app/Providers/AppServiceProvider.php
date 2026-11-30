<?php

namespace App\Providers;

use App\Services\Messaging\LogChannel;
use App\Services\Messaging\NotificationChannel;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Swap for a WhatsApp Business implementation once credentials exist (admin/Settings → Integrations).
        $this->app->bind(NotificationChannel::class, LogChannel::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Mackenzie client portal: each kind of action has its own allowance per visitor.
        $by = fn ($r) => ($r->user()?->id ?: $r->ip()).'|'.substr((string) $r->header('X-Draft-Token'), 0, 16);
        \Illuminate\Support\Facades\RateLimiter::for('portal-read', fn ($r) => \Illuminate\Cache\RateLimiting\Limit::perMinute(120)->by('pr|'.$by($r)));
        \Illuminate\Support\Facades\RateLimiter::for('portal-save', fn ($r) => \Illuminate\Cache\RateLimiting\Limit::perMinute(40)->by('ps|'.$by($r)));
        \Illuminate\Support\Facades\RateLimiter::for('portal-upload', fn ($r) => \Illuminate\Cache\RateLimiting\Limit::perMinute(40)->by('pu|'.$by($r)));
        \Illuminate\Support\Facades\RateLimiter::for('client-register', fn ($r) => \Illuminate\Cache\RateLimiting\Limit::perMinute(6)->by('cr|'.$r->ip()));
        \Illuminate\Support\Facades\RateLimiter::for('client-verify', fn ($r) => \Illuminate\Cache\RateLimiting\Limit::perMinute(10)->by('cv|'.$r->ip()));
        \Illuminate\Support\Facades\RateLimiter::for('client-resend', fn ($r) => \Illuminate\Cache\RateLimiting\Limit::perMinute(3)->by('cs|'.$r->ip()));
        \Illuminate\Support\Facades\RateLimiter::for('client-write', fn ($r) => \Illuminate\Cache\RateLimiting\Limit::perMinute(30)->by('cw|'.($r->user()?->id ?: $r->ip())));

        // Uploaded documents, photos and signatures on Bunny.net Storage (FILESYSTEM_DISK=bunny).
        \Illuminate\Support\Facades\Storage::extend('bunny', function ($app, array $config) {
            $adapter = new \App\Support\BunnyStorageAdapter((string) $config['zone'], (string) $config['key'], (string) ($config['region'] ?? ''),
                ! empty($config['fallback_root']) && is_dir($config['fallback_root']) ? new \League\Flysystem\Local\LocalFilesystemAdapter($config['fallback_root']) : null);

            return new \Illuminate\Filesystem\FilesystemAdapter(new \League\Flysystem\Filesystem($adapter, $config), $adapter, $config);
        });

        // Property Insights: every listing, sale and rental feeds the insights engine as it is saved (never blocks the save).
        \App\Models\Listing::saved(fn ($l) => \App\Services\Insights\CrmSync::quietly(fn ($s) => $s->listing($l)));
        \App\Models\Deal::saved(fn ($d) => \App\Services\Insights\CrmSync::quietly(fn ($s) => $s->deal($d->loadMissing('listing'))));
        \App\Models\Rental::saved(fn ($r) => \App\Services\Insights\CrmSync::quietly(fn ($s) => $s->rental($r)));

        // Behind cPanel's Apache the app may not see the original scheme; keep generated links (upload links,
        // reset emails) on https whenever APP_URL is https.
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        // Reset / invite emails point at the static login page, which switches to "set password" mode.
        ResetPassword::createUrlUsing(fn ($user, string $token) => $user->hasRole('client') // Mackenzie: clients reset in the portal
            ? url('/client/#/reset?token='.$token.'&email='.urlencode($user->email))
            : url('/auth/Login.html?token='.$token.'&email='.urlencode($user->email)));

        // Same branded layout as every other system email. New (invited) users get a welcome, others a reset.
        ResetPassword::toMailUsing(function ($user, string $token) {
            $s = \App\Models\Setting::current();
            $url = url('/auth/Login.html?token='.$token.'&email='.urlencode($user->email));
            $minutes = config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60);
            $invited = $user->status === 'invited';
            $first = strtok((string) $user->name, ' ');

            return (new \Illuminate\Notifications\Messages\MailMessage)
                ->subject($invited ? 'Welcome to '.$s->company_name.' — set your password' : 'Reset your '.($s->system_name ?: 'Mackenzie Bonds CRM').' password')
                ->view(['emails.branded', 'emails.branded-text'], $invited ? [
                    'heading' => 'Welcome, '.$first,
                    'body' => "An account has been created for you on {$s->system_name}, {$s->company_name}'s workspace for sales, people, documents and training.\n\nSet your password to sign in for the first time.",
                    'actionUrl' => $url, 'actionText' => 'Set my password',
                    'note' => "This link expires in {$minutes} minutes. If it has expired, use \"Forgot password?\" on the sign-in page.",
                ] : [
                    'heading' => 'Reset your password',
                    'body' => "Hi {$first},\n\nWe received a request to reset the password for your {$s->system_name} account.",
                    'actionUrl' => $url, 'actionText' => 'Choose a new password',
                    'note' => "This link expires in {$minutes} minutes. If you didn't ask for this, you can ignore this email — your password stays the same.",
                ]);
        });
    }
}
