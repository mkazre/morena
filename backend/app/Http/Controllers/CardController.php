<?php

namespace App\Http\Controllers;

use App\Models\AgentCard;
use App\Models\Deal;
use App\Models\Lead;
use App\Models\Listing;
use App\Services\FileStore;
use App\Services\LeadScoring;
use App\Services\Mailer;
use App\Services\Notifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The public digital business card: https://app…/card/{slug}. No sign-in. The enquiry form creates a lead in the CRM
 * (source "Digital business card", assigned to the card's agent), who gets a bell notification and an email.
 */
class CardController extends Controller
{
    /** Mackenzie Bonds: the card's "I'd like to…" choices are the services clients can apply for (Services & Intake), plus "Something else". */
    public static function intents(): array
    {
        return \App\Models\Service::ordered()->where('active', true)->where('public', true)->pluck('name', 'slug')
            ->mapWithKeys(fn ($name, $slug) => ['svc-'.$slug => $name])->all() + ['other' => 'Something else'];
    }

    private function find(string $slug): ?AgentCard
    {
        return AgentCard::with('staff.user', 'staff.branch', 'staff.certification')->where('slug', strtolower($slug))->first();
    }

    private function live(string $slug): AgentCard
    {
        $card = $this->find($slug);
        abort_unless($card && $card->isLive(), 404);

        return $card;
    }

    public function show(Request $request, string $slug)
    {
        $card = $this->find($slug);
        $company = \App\Models\Setting::current();
        if (! $card || ! $card->isLive()) {
            return response()->view('card.unavailable', ['company' => $company], 404);
        }
        $preview = $request->boolean('preview');
        if (! $preview && ! preg_match('/bot|crawl|spider|preview|facebookexternalhit|whatsapp|slurp|linkedin/i', (string) $request->userAgent())) {
            $card->track('view');
            if ($request->query('src') === 'qr') {
                $card->track('qr');
            }
        }
        $staff = $card->staff;
        $listings = $card->show_listings
            ? Listing::where('agent_id', $staff->id)->whereIn('status', ['active', 'under_offer'])->latest('listed_at')->latest()->take(8)->get()
            : collect();
        $sold = Deal::forAgent($staff->id)->where('status', 'closed')->count();
        $years = $staff->start_date ? (int) floor($staff->start_date->diffInYears(now())) : null;

        return response()->view('card.show', [
            'card' => $card, 'r' => $card->resolved(), 'listings' => $listings, 'intents' => self::intents(), 'preview' => $preview,
            'stats' => array_filter(['listings' => $listings->count() ?: null, 'sold' => $sold ?: null, 'years' => $years ?: null]),
            'formToken' => Crypt::encryptString((string) time()),
            'types' => Listing::PROPERTY_TYPES,
        ])->header('Cache-Control', 'no-store');
    }

    public function photo(string $slug)
    {
        $card = $this->live($slug);
        abort_unless($card->photo_path, 404);

        return FileStore::serve($card->photo_path, null, null, true, ['Cache-Control' => 'public, max-age=604800']);
    }

    /** "Save contact" — a vCard (with the photo) the phone adds straight to contacts. */
    public function vcard(Request $request, string $slug)
    {
        $card = $this->live($slug);
        $r = $card->resolved();
        $esc = fn ($v) => str_replace(["\\", ';', ',', "\r\n", "\n"], ['\\\\', '\;', '\,', '\n', '\n'], (string) $v);
        [$first, $last] = [Str::before($r['name'], ' '), Str::contains($r['name'], ' ') ? Str::after($r['name'], ' ') : ''];
        $lines = ['BEGIN:VCARD', 'VERSION:3.0', 'N:'.$esc($last).';'.$esc($first).';;;', 'FN:'.$esc($r['name']),
            'ORG:'.$esc($r['company']), 'TITLE:'.$esc($r['job_title'])];
        if ($r['phone']) {
            $lines[] = 'TEL;TYPE=CELL,VOICE:'.$r['phone'];
        }
        if ($r['office_phone'] && $r['office_phone'] !== $r['phone']) {
            $lines[] = 'TEL;TYPE=WORK,VOICE:'.$r['office_phone'];
        }
        if ($r['email']) {
            $lines[] = 'EMAIL;TYPE=INTERNET,WORK:'.$r['email'];
        }
        $lines[] = 'URL:'.$card->url();
        if ($r['website']) {
            $lines[] = 'URL;TYPE=WORK:'.$r['website'];
        }
        if ($r['company_address']) {
            $lines[] = 'ADR;TYPE=WORK:;;'.$esc($r['company_address']).';;;;';
        }
        foreach ($r['socials'] as $k => $url) {
            $lines[] = 'X-SOCIALPROFILE;TYPE='.$k.':'.$url;
        }
        $lines[] = 'NOTE:'.$esc(trim(($r['headline'] ? $r['headline'].' — ' : '').'Digital business card: '.$card->url()));
        if ($card->photo_path) {
            try {
                $bytes = Storage::get($card->photo_path);
                if ($bytes && strlen($bytes) < 600000) {
                    $type = str_ends_with(strtolower($card->photo_path), '.png') ? 'PNG' : 'JPEG';
                    $lines[] = 'PHOTO;ENCODING=b;TYPE='.$type.':'.base64_encode($bytes);
                }
            } catch (\Throwable) {
                // the card still saves without a photo
            }
        }
        $lines[] = 'REV:'.now()->utc()->format('Ymd\THis\Z');
        $lines[] = 'END:VCARD';
        // vCard lines are folded at 75 octets.
        $out = implode("\r\n", array_map(fn ($l) => rtrim(chunk_split($l, 74, "\r\n ")), $lines))."\r\n";
        $card->track('save');

        return response($out, 200, ['Content-Type' => 'text/vcard; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.Str::slug($r['name']).'.vcf"', 'Cache-Control' => 'no-store']);
    }

    /** POST /card/{slug}/track — taps on the card's buttons (navigator.sendBeacon). */
    public function track(Request $request, string $slug)
    {
        $card = $this->find($slug);
        $event = (string) $request->input('e', $request->getContent());
        if ($card && $card->isLive() && in_array($event, ['call', 'whatsapp', 'email', 'share', 'website', 'social', 'listing'], true)) {
            $card->track($event);
        }

        return response()->noContent();
    }

    /** POST /card/{slug}/lead — the enquiry form. */
    public function lead(Request $request, string $slug, Notifier $notifier, Mailer $mailer)
    {
        $card = $this->live($slug);
        // Bots: a hidden field people never fill in, and forms sent within 2 seconds of the page loading.
        $loadedAt = rescue(fn () => (int) Crypt::decryptString((string) $request->input('t')), 0, report: false);
        if (filled($request->input('company_url')) || ! $loadedAt || time() - $loadedAt < 2) {
            return response()->json(['ok' => true, 'message' => 'Thank you — your message has been sent.']); // look successful to the bot
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'required_without:email', 'string', 'max:30', 'regex:/^[0-9 +()\-]{7,30}$/'],
            'email' => ['nullable', 'required_without:phone', 'email', 'max:255'],
            'intent' => ['required', Rule::in(array_keys(self::intents()))],
            'area' => ['nullable', 'string', 'max:120'],
            'budget' => ['nullable', 'string', 'max:60'],
            'message' => ['nullable', 'string', 'max:2000'],
            'contact_by' => ['nullable', Rule::in(['call', 'whatsapp', 'email'])],
            'listing_id' => ['nullable', 'integer'],
            'marketing' => ['nullable', 'boolean'],
        ], [
            'phone.required_without' => 'Please give a phone number or an email address so we can get back to you.',
            'email.required_without' => 'Please give a phone number or an email address so we can get back to you.',
            'phone.regex' => 'Please enter a valid phone number.',
        ]);
        $staff = $card->staff;
        $listing = isset($data['listing_id']) ? Listing::where('agent_id', $staff->id)->find($data['listing_id']) : null;
        $summary = $listing
            ? 'Interested in: '.$listing->title.' ('.$listing->suburb.', R '.number_format((float) $listing->price, 0, '.', ' ').')'
            : implode(' · ', array_filter([self::intents()[$data['intent']], $data['area'] ?? null, isset($data['budget']) && $data['budget'] !== '' ? 'Budget '.$data['budget'] : null]));
        $contactBy = ['call' => 'a phone call', 'whatsapp' => 'WhatsApp', 'email' => 'email'][$data['contact_by'] ?? ''] ?? null;
        $enquiry = trim(implode("\n", array_filter([
            'Enquiry from '.$card->resolved()['name'].'’s digital business card on '.now()->format('j M Y H:i').'.',
            'Interested in: '.self::intents()[$data['intent']],
            $listing ? 'Listing: '.$listing->title.' — '.$listing->suburb : null,
            filled($data['area'] ?? null) ? 'Area: '.$data['area'] : null,
            filled($data['budget'] ?? null) ? 'Budget: '.$data['budget'] : null,
            $contactBy ? 'Prefers '.$contactBy : null,
            filled($data['message'] ?? null) ? "Message:\n".$data['message'] : null,
        ])));
        $marketing = (bool) ($data['marketing'] ?? false);

        // The same person enquiring again on the same agent's card updates their lead instead of adding another.
        $existing = \App\Http\Controllers\Api\V1\LeadController::duplicates($data['phone'] ?? null, $data['email'] ?? null)
            ->first(fn ($l) => $l->assigned_agent_id === $staff->id && $l->status !== 'converted');
        if ($existing) {
            $existing->fill([
                'interest_description' => mb_substr($summary, 0, 255),
                'enquiry' => mb_substr($enquiry."\n\n— Earlier —\n".$existing->enquiry, 0, 10000),
                'phone' => $existing->phone ?: ($data['phone'] ?? null), 'email' => $existing->email ?: ($data['email'] ?? null),
                'status' => in_array($existing->status, ['lost'], true) ? 'new' : $existing->status,
            ]);
            if ($marketing && ! $existing->marketing_consent) {
                $existing->fill(['marketing_consent' => true, 'consent_source' => 'Digital business card']);
            }
            $existing->save();
            $existing->touch();
            $lead = $existing;
        } else {
            $lead = Lead::create([
                'name' => $data['name'], 'phone' => $data['phone'] ?? null, 'email' => $data['email'] ?? null,
                'interest_description' => mb_substr($summary, 0, 255), 'enquiry' => $enquiry, 'source' => 'business_card',
                'assigned_agent_id' => $staff->id, 'marketing_consent' => $marketing, 'consent_source' => 'Digital business card',
            ]);
        }
        $card->track('lead');

        // Tell the agent straight away: the bell, and an email with everything they need to call back.
        $agentUser = $staff->user;
        $leadsPage = $agentUser?->hasRole('agent') ? '/portal/MyLeads.html' : '/sales/Leads.html';
        $notifier->send($agentUser, 'lead', ($existing ? 'Repeat enquiry' : 'New lead').' from your business card: '.$lead->name, $summary, $leadsPage);
        if ($agentUser?->email) {
            $mailer->send($agentUser->email, 'New enquiry from your digital business card — '.$lead->name,
                "Hi {$card->resolved()['first_name']},\n\n{$lead->name} just sent you an enquiry from your digital business card"
                .($existing ? ' (they have enquired before — the lead has been updated)' : '').".\n\n"
                .'Phone: '.($data['phone'] ?? '—')."\nEmail: ".($data['email'] ?? '—')."\n\n".$enquiry
                ."\n\nLeads followed up within 5 minutes are far more likely to convert — call them now.",
                $lead, null, $data['email'] ?? null,
                ['heading' => 'New business card lead', 'actionUrl' => url($leadsPage), 'actionText' => 'Open my leads']);
        }
        // A short thank-you to the customer, with the agent's details.
        if (! empty($data['email'])) {
            $r = $card->resolved();
            $mailer->send($data['email'], 'Thank you for contacting '.$r['name'].' — '.$r['company'],
                'Hi '.Str::before($data['name'], ' ').",\n\nThank you for your enquiry. ".$r['name'].' ('.$r['job_title'].') has received your message and will be in touch shortly'
                .($contactBy ? ' by '.$contactBy : '').".\n\n"
                .($r['phone'] ? 'You can also reach '.$r['first_name'].' directly on '.$r['phone'].".\n" : '')
                ."\nSave ".$r['first_name'].'’s details to your phone: '.url('/card/'.$card->slug.'/contact.vcf'),
                $lead, null, $r['email'],
                ['heading' => 'We’ve received your enquiry', 'actionUrl' => $card->url(), 'actionText' => 'View '.$r['first_name'].'’s card']);
        }

        return response()->json(['ok' => true, 'message' => 'Thank you, '.Str::before($data['name'], ' ').'! '.$card->resolved()['first_name'].' will be in touch shortly.',
            'score' => LeadScoring::score($lead)]);
    }
}
