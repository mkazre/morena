<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Client;
use App\Models\ClientProperty;
use App\Models\Deal;
use App\Models\Lead;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The company client database: keeping it filled (from deals, leads and imports, without duplicates),
 * the automatic birthday / property-anniversary messages, and group mailings.
 */
class ClientBook
{
    public const DEFAULT_MESSAGES = [
        'birthday_enabled' => true,
        'birthday_subject' => 'Happy birthday, {first_name}!',
        'birthday_body' => "Dear {first_name}\n\nEveryone at {company} wishes you a very happy birthday. We hope your year ahead is filled with joy and good things.\n\nIf there's ever anything we can help you with — buying, selling, renting or a valuation — we're only a call away.\n\nWarm regards\nThe {company} team",
        'anniversary_enabled' => true,
        'anniversary_subject' => 'Happy {years} in your home, {first_name}!',
        'anniversary_body' => "Dear {first_name}\n\nIt's {years} since {property} was registered in your name — congratulations, and thank you for choosing {company}.\n\nCurious what your property is worth today? Reply to this email for a free, no-obligation valuation.\n\nWarm regards\nThe {company} team",
    ];

    public function __construct(private Mailer $mailer) {}

    public static function messages(): array
    {
        return array_merge(self::DEFAULT_MESSAGES, Setting::current()->client_messages ?? []);
    }

    // ---- Matching & syncing ---------------------------------------------------------------------

    public static function digits(?string $v): string
    {
        $d = preg_replace('/\D/', '', (string) $v);

        return str_starts_with($d, '27') && strlen($d) === 11 ? '0'.substr($d, 2) : $d; // +27 82… = 082…
    }

    /** Find an existing client by ID / registration number, then email, then phone. */
    public function find(?string $idNumber, ?string $email, ?string $phone): ?Client
    {
        $id = strtoupper(preg_replace('/\s+/', '', (string) $idNumber));
        if ($id !== '' && ($c = Client::whereRaw("upper(replace(id_number, ' ', '')) = ?", [$id])->first())) {
            return $c;
        }
        if ($email && ($c = Client::whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->first())) {
            return $c;
        }
        $p = self::digits($phone);

        return strlen($p) >= 9 ? Client::where('phone_digits', $p)->first() : null;
    }

    /** Create or update a client; blank values never overwrite what the office already captured. */
    public function upsert(array $data, string $source, ?string $group = null, ?int $by = null): Client
    {
        $data = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $data);
        $client = $this->find($data['id_number'] ?? null, $data['email'] ?? null, $data['phone'] ?? null) ?? new Client(['source' => $source, 'created_by' => $by]);
        foreach (['name', 'type', 'id_number', 'phone', 'email', 'area', 'interest', 'date_of_birth', 'lead_id'] as $k) {
            if (! empty($data[$k]) && empty($client->{$k})) {
                $client->{$k} = $data[$k];
            }
        }
        if (! empty($data['marketing_consent']) && ! $client->marketing_consent && ! $client->opted_out_at) {
            $client->fill(['marketing_consent' => true, 'consent_recorded_at' => now(), 'consent_source' => $data['consent_source'] ?? ucfirst($source)]);
        }
        if ($group) {
            $client->addGroup($group);
        }
        $client->save();

        return $client;
    }

    /** Buyer and seller of a deal go into the client book, linked to the property (for the anniversary). */
    public function syncDeal(Deal $deal): void
    {
        foreach (['seller', 'buyer'] as $role) {
            $name = trim((string) $deal->{$role.'_name'});
            if ($name === '' || $deal->status === 'lost') {
                continue;
            }
            $phone = $deal->{$role.'_phone'} ?: ($role === 'buyer' ? $deal->lead?->phone : $deal->seller?->phone);
            $email = $deal->{$role.'_email'} ?: ($role === 'buyer' ? $deal->lead?->email : $deal->seller?->email);
            $client = $this->upsert(['name' => $name, 'type' => $deal->{$role.'_type'} ?: 'individual', 'id_number' => $deal->{$role.'_id_number'},
                'phone' => $phone, 'email' => $email, 'area' => $deal->listing?->suburb,
                'marketing_consent' => $role === 'buyer' ? $deal->lead?->marketing_consent : false, 'consent_source' => 'Lead'], 'deal', $role);
            ClientProperty::updateOrCreate(['client_id' => $client->id, 'deal_id' => $deal->id, 'role' => $role],
                ['property' => $deal->property_title, 'registered_on' => $deal->registration_date?->toDateString()]);
        }
    }

    /** Bring leads (e.g. Property24 enquiries) into the client book as prospects. */
    public function importLeads(?string $source, ?int $by): array
    {
        $added = 0;
        $updated = 0;
        Lead::query()->when($source, fn ($q) => $q->where('source', $source))->orderBy('id')->chunk(200, function ($leads) use (&$added, &$updated, $by) {
            foreach ($leads as $l) {
                if (! $l->email && ! $l->phone) {
                    continue;
                }
                $existing = $this->find(null, $l->email, $l->phone);
                $this->upsert(['name' => $l->name, 'phone' => $l->phone, 'email' => $l->email, 'interest' => $l->interest_description, 'lead_id' => $l->id,
                    'marketing_consent' => $l->marketing_consent, 'consent_source' => 'Lead'], $l->source === 'portal' ? 'property24' : 'lead', 'prospect', $by);
                $existing ? $updated++ : $added++;
            }
        });

        return ['added' => $added, 'updated' => $updated];
    }

    /**
     * CSV import (e.g. a Property24 lead export). Flexible headings: name / first name + surname, email,
     * phone / cell / contact number, id number, area / suburb, group, birthday, consent, interest / message.
     */
    public function importCsv(string $path, string $source, ?string $group, bool $consentGiven, ?int $by): array
    {
        $rows = array_map('str_getcsv', preg_split('/\r\n|\n|\r/', trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($path)))));
        $head = array_map(fn ($h) => strtolower(trim(preg_replace('/[^a-z0-9 ]/i', ' ', $h))), array_shift($rows) ?? []);
        $head = array_map(fn ($h) => preg_replace('/\s+/', ' ', $h), $head);
        $col = fn (array $names) => collect($names)->map(fn ($n) => array_search($n, $head, true))->first(fn ($i) => $i !== false);
        $idx = [
            'name' => $col(['name', 'full name', 'client', 'client name', 'contact name', 'lead name']), 'first' => $col(['first name', 'firstname', 'name first']),
            'last' => $col(['surname', 'last name', 'lastname']), 'email' => $col(['email', 'email address', 'e mail']),
            'phone' => $col(['phone', 'cell', 'mobile', 'cellphone', 'contact number', 'phone number', 'telephone', 'tel', 'mobile number']),
            'id' => $col(['id', 'id number', 'id no', 'identity number', 'registration number', 'reg number']),
            'area' => $col(['area', 'suburb', 'location', 'city', 'town', 'listing suburb', 'property suburb']),
            'group' => $col(['group', 'type', 'category']), 'dob' => $col(['birthday', 'date of birth', 'dob', 'birth date']),
            'consent' => $col(['consent', 'marketing consent', 'opt in']), 'interest' => $col(['interest', 'message', 'enquiry', 'comments', 'notes', 'listing', 'property']),
        ];
        abort_if($idx['name'] === null && $idx['first'] === null, 422, 'The file needs a "name" column (or "first name" and "surname").');
        $added = 0;
        $updated = 0;
        $skipped = [];
        foreach ($rows as $n => $r) {
            $get = fn ($k) => $idx[$k] !== null ? trim((string) ($r[$idx[$k]] ?? '')) : '';
            $name = $get('name') ?: trim($get('first').' '.$get('last'));
            if ($name === '') {
                continue;
            }
            $email = filter_var($get('email'), FILTER_VALIDATE_EMAIL) ? $get('email') : null;
            if (! $email && ! $get('phone')) {
                $skipped[] = ['row' => $n + 2, 'name' => $name, 'reason' => 'no email or phone'];

                continue;
            }
            $g = strtolower($get('group'));
            $g = collect(array_keys(Client::GROUPS))->first(fn ($k) => str_starts_with($g, $k)) ?? $group;
            $dob = $get('dob') ? rescue(fn () => Carbon::parse($get('dob'))->toDateString(), null, false) : null;
            $existing = $this->find($get('id'), $email, $get('phone'));
            $this->upsert(['name' => $name, 'email' => $email, 'phone' => $get('phone'), 'id_number' => $get('id'), 'area' => $get('area'),
                'date_of_birth' => $dob, 'interest' => mb_substr($get('interest'), 0, 500) ?: null,
                'marketing_consent' => $consentGiven || in_array(strtolower($get('consent')), ['yes', 'y', '1', 'true'], true),
                'consent_source' => $source === 'property24' ? 'Property24 enquiry' : 'Import'], $source, $g, $by);
            $existing ? $updated++ : $added++;
        }

        return ['added' => $added, 'updated' => $updated, 'skipped' => $skipped];
    }

    // ---- Birthdays & anniversaries --------------------------------------------------------------

    /** Clients with a birthday on $day (29 Feb birthdays are celebrated on 28 Feb in other years). */
    public function birthdays(Carbon $day): Collection
    {
        return Client::where('is_active', true)->whereNotNull('date_of_birth')->get()
            ->filter(fn ($c) => $this->sameDay($c->date_of_birth, $day))->values();
    }

    /** Properties whose registration anniversary (1 year or more) falls on $day. */
    public function anniversaries(Carbon $day): Collection
    {
        return ClientProperty::with('client')->whereNotNull('registered_on')->where('registered_on', '<', $day->copy()->subYear()->addDay()->toDateString())->get()
            ->filter(fn ($p) => $p->client?->is_active && $this->sameDay($p->registered_on, $day))->values();
    }

    private function sameDay(Carbon $date, Carbon $day): bool
    {
        if ($date->month === 2 && $date->day === 29 && ! $day->isLeapYear()) {
            return $day->month === 2 && $day->day === 28;
        }

        return $date->month === $day->month && $date->day === $day->day;
    }

    /** Send today's automatic messages (once per client per year). Returns what was sent and what still needs a personal touch. */
    public function sendCelebrations(?Carbon $day = null): array
    {
        $day ??= now()->startOfDay();
        $m = self::messages();
        $company = Setting::current()->company_name ?: 'Morena Properties';
        $out = ['birthdays' => [], 'anniversaries' => [], 'emailed' => 0];

        foreach ($this->birthdays($day) as $c) {
            $entry = ['client' => $c, 'emailed' => false];
            if ($m['birthday_enabled'] && $c->birthday_greeted_year !== $day->year && $c->canMarket()) {
                $vals = ['first_name' => $c->firstName(), 'name' => $c->name, 'company' => $company];
                $log = $this->mailer->send($c->email, Mailer::fill($m['birthday_subject'], $vals), Mailer::fill($m['birthday_body'], $vals), $c, null, null, ['optOutUrl' => $c->optOutUrl()]);
                if ($log->status === 'sent') {
                    $c->update(['birthday_greeted_year' => $day->year, 'last_contacted_at' => now()]);
                    $entry['emailed'] = true;
                    $out['emailed']++;
                }
            }
            $out['birthdays'][] = $entry;
        }
        foreach ($this->anniversaries($day) as $p) {
            $c = $p->client;
            $years = $day->year - $p->registered_on->year;
            $entry = ['client' => $c, 'property' => $p, 'years' => $years, 'emailed' => false];
            if ($m['anniversary_enabled'] && $p->anniversary_greeted_year !== $day->year && $c->canMarket()) {
                $vals = ['first_name' => $c->firstName(), 'name' => $c->name, 'company' => $company, 'property' => $p->property, 'years' => $years.' year'.($years === 1 ? '' : 's')];
                $log = $this->mailer->send($c->email, Mailer::fill($m['anniversary_subject'], $vals), Mailer::fill($m['anniversary_body'], $vals), $c, null, null, ['optOutUrl' => $c->optOutUrl()]);
                if ($log->status === 'sent') {
                    $p->update(['anniversary_greeted_year' => $day->year]);
                    $c->update(['last_contacted_at' => now()]);
                    $entry['emailed'] = true;
                    $out['emailed']++;
                }
            }
            $out['anniversaries'][] = $entry;
        }

        return $out;
    }

    // ---- Group mailings -------------------------------------------------------------------------

    /** Clients a mailing would go to: marketable, matching the groups / area / search. */
    public function audience(array $a): Builder
    {
        return Client::marketable()
            ->when(! empty($a['groups']), fn ($q) => $q->where(fn ($w) => collect($a['groups'])->each(fn ($g) => $w->orWhere('groups', 'like', '%"'.$g.'"%'))))
            ->when(! empty($a['area']), fn ($q) => $q->where('area', 'like', '%'.$a['area'].'%'))
            ->when(! empty($a['search']), fn ($q) => $q->where(fn ($w) => $w->where('interest', 'like', '%'.$a['search'].'%')->orWhere('notes', 'like', '%'.$a['search'].'%')));
    }

    public function queue(Campaign $c): Campaign
    {
        abort_unless($c->status === 'draft', 422, 'This mailing has already been sent.');
        $clients = $this->audience($c->audience ?? [])->get(['id', 'email']);
        abort_if($clients->isEmpty(), 422, 'Nobody matches this audience (only clients with an email who may receive marketing are included).');
        $seen = [];
        foreach ($clients as $cl) {
            $email = mb_strtolower($cl->email);
            if (isset($seen[$email])) {
                continue; // one email per address
            }
            $seen[$email] = true;
            CampaignRecipient::create(['campaign_id' => $c->id, 'client_id' => $cl->id, 'email' => $cl->email]);
        }
        $c->update(['status' => 'sending', 'total' => count($seen), 'queued_at' => now()]);

        return $c->fresh();
    }

    /** Send the next batch (called every minute by the scheduler, so a large mailing never times out). */
    public function sendBatch(int $limit = 40): int
    {
        $sent = 0;
        $company = Setting::current()->company_name ?: 'Morena Properties';
        foreach (Campaign::where('status', 'sending')->orderBy('id')->get() as $c) {
            $isImage = $c->attachment_path && preg_match('/\.(png|jpe?g|gif|webp)$/i', $c->attachment_path);
            foreach ($c->recipients()->with('client')->where('status', 'pending')->limit($limit - $sent)->get() as $r) {
                $cl = $r->client;
                if (! $cl || ! $cl->canMarket()) {
                    $r->update(['status' => 'failed', 'error' => 'Opted out or no longer active']);
                    $c->increment('skipped');

                    continue;
                }
                $vals = ['first_name' => $cl->firstName(), 'name' => $cl->name, 'company' => $company, 'area' => $cl->area];
                $extra = ['optOutUrl' => $cl->optOutUrl()]
                    + ($c->attachment_path ? ($isImage ? ['flyerPath' => $c->attachment_path] : ['attachments' => [[$c->attachment_path, $c->attachment_name]]]) : []);
                $log = $this->mailer->send($r->email, Mailer::fill($c->subject, $vals), Mailer::fill($c->body, $vals), $cl, $c->creator, null, $extra);
                $r->update(['status' => $log->status === 'sent' ? 'sent' : 'failed', 'error' => $log->error, 'sent_at' => now()]);
                $c->increment($log->status === 'sent' ? 'sent' : 'failed');
                if ($log->status === 'sent') {
                    $cl->update(['last_contacted_at' => now()]);
                }
                $sent++;
            }
            if (! $c->recipients()->where('status', 'pending')->exists()) {
                $c->update(['status' => 'sent', 'sent_at' => now()]);
                app(Notifier::class)->send($c->created_by, 'campaign', 'Mailing sent: '.$c->subject, $c->sent.' delivered'.($c->failed ? ', '.$c->failed.' failed' : '').($c->skipped ? ', '.$c->skipped.' skipped (opted out)' : ''), '/sales/Clients.html?tab=mailings');
            }
            if ($sent >= $limit) {
                break;
            }
        }

        return $sent;
    }

    /** POPIA opt-out from the link in any marketing email. */
    public function optOut(Client $c, ?string $reason): void
    {
        $c->update(['opted_out_at' => $c->opted_out_at ?? now(), 'opt_out_reason' => $reason ? mb_substr($reason, 0, 500) : $c->opt_out_reason,
            'marketing_consent' => false, 'is_active' => false]);
        app(Notifier::class)->send(app(Notifier::class)->role(['admin']), 'optout', $c->name.' opted out of marketing',
            $reason ? mb_substr($reason, 0, 140) : 'Deactivated automatically (POPIA).', '/sales/Clients.html?id='.$c->id, 'optout-'.$c->id);
    }
}
