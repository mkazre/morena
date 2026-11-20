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
        $this->app->scoped(\App\Services\Push::class);
        $this->app->scoped(\App\Services\Webhooks::class);
        // Swap for a WhatsApp Business implementation once credentials exist (admin/Settings → Integrations).
        $this->app->bind(NotificationChannel::class, LogChannel::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Uploaded documents, photos and signatures on Bunny.net Storage (FILESYSTEM_DISK=bunny).
        \Illuminate\Support\Facades\Storage::extend('bunny', function ($app, array $config) {
            $adapter = new \App\Support\BunnyStorageAdapter((string) $config['zone'], (string) $config['key'], (string) ($config['region'] ?? ''),
                ! empty($config['fallback_root']) && is_dir($config['fallback_root']) ? new \League\Flysystem\Local\LocalFilesystemAdapter($config['fallback_root']) : null,
                (string) ($config['root'] ?? ''));

            return new \Illuminate\Filesystem\FilesystemAdapter(new \League\Flysystem\Filesystem($adapter, $config), $adapter, $config);
        });

        // White-label: public pages and emails get the agency's colours as $bp (primary, dark, light).
        \Illuminate\Support\Facades\View::composer(['emails.*', 'card.*', 'insights.*', 'optout', 'showday', 'track'], function ($view) {
            $view->with('bp', \App\Models\Setting::current()->palette());
        });

        // Webhooks (Settings → Developers): the agency's own systems hear about leads, deals and listings.
        $hook = fn (string $event, array $data) => app(\App\Services\Webhooks::class)->dispatch($event, $data);
        $leadData = fn ($l) => ['lead' => ['id' => $l->id, 'name' => $l->name, 'phone' => $l->phone, 'email' => $l->email, 'source' => $l->source, 'status' => $l->status,
            'interest' => $l->interest_description, 'agent' => $l->agent?->user?->name, 'created_at' => $l->created_at?->toIso8601String()]];
        $dealData = fn ($d) => ['deal' => ['id' => $d->id, 'property' => $d->property_title, 'sale_value' => $d->sale_value, 'status' => $d->status,
            'stage' => $d->stage?->name, 'buyer' => $d->buyer_name, 'seller' => $d->seller_name, 'updated_at' => $d->updated_at?->toIso8601String()]];
        $listingData = fn ($l) => ['listing' => ['id' => $l->id, 'title' => $l->title, 'suburb' => $l->suburb, 'price' => $l->price, 'status' => $l->status,
            'type' => $l->property_type, 'beds' => $l->beds, 'baths' => $l->baths]];
        \App\Models\Lead::created(function ($l) use ($hook, $leadData) {
            $hook('lead.created', $leadData($l));
            $l->assigned_agent_id && $hook('lead.assigned', $leadData($l));
        });
        \App\Models\Lead::updated(fn ($l) => $l->wasChanged('assigned_agent_id') && $l->assigned_agent_id && $hook('lead.assigned', $leadData($l)));
        \App\Models\Deal::created(fn ($d) => $hook('deal.created', $dealData($d)));
        \App\Models\Deal::updated(function ($d) use ($hook, $dealData) {
            $d->wasChanged('pipeline_stage_id') && $hook('deal.stage_changed', $dealData($d) + ['previous_stage' => \App\Models\PipelineStage::find($d->getOriginal('pipeline_stage_id'))?->name]);
            $d->wasChanged('status') && $d->status === 'closed' && $hook('deal.closed', $dealData($d));
        });
        \App\Models\Listing::created(fn ($l) => $hook('listing.created', $listingData($l)));
        \App\Models\Listing::updated(fn ($l) => $l->wasChanged(['price', 'status', 'title']) && $hook('listing.updated', $listingData($l) + ['changed' => array_keys(array_intersect_key($l->getChanges(), array_flip(['price', 'status', 'title'])))]));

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
        ResetPassword::createUrlUsing(fn ($user, string $token) => url('/auth/Login.html?token='.$token.'&email='.urlencode($user->email)));

        // Same branded layout as every other system email. New (invited) users get a welcome, others a reset.
        ResetPassword::toMailUsing(function ($user, string $token) {
            $s = \App\Models\Setting::current();
            $url = url('/auth/Login.html?token='.$token.'&email='.urlencode($user->email));
            $minutes = config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60);
            $invited = $user->status === 'invited';
            $first = strtok((string) $user->name, ' ');

            return (new \Illuminate\Notifications\Messages\MailMessage)
                ->subject($invited ? 'Welcome to '.$s->company_name.' — set your password' : 'Reset your '.($s->system_name ?: 'Morena CRM').' password')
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
