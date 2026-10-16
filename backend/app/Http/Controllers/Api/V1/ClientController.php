<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\Client;
use App\Models\ClientProperty;
use App\Models\Deal;
use App\Models\EmailLog;
use App\Models\Setting;
use App\Services\ClientBook;
use App\Services\FileStore;
use App\Services\Mailer;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The company client database (office staff): clients, groups, imports, celebrations, group mailings. */
class ClientController extends Controller
{
    public function __construct(private ClientBook $book) {}

    public function index(Request $request)
    {
        $term = trim((string) $request->input('search'));
        $digits = ClientBook::digits($term);
        $status = $request->input('status', 'active');
        $q = Client::withCount('properties')
            ->when($status === 'active', fn ($q) => $q->where('is_active', true))
            ->when($status === 'inactive', fn ($q) => $q->where('is_active', false))
            ->when($status === 'opted_out', fn ($q) => $q->whereNotNull('opted_out_at'))
            ->when($request->filled('group'), fn ($q) => $q->inGroup($request->input('group')))
            ->when($request->filled('area'), fn ($q) => $q->where('area', 'like', '%'.$request->input('area').'%'))
            ->when($request->filled('source'), fn ($q) => $q->where('source', $request->input('source')))
            ->when($request->boolean('marketable'), fn ($q) => $q->marketable())
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%$term%")->orWhere('email', 'like', "%$term%")
                ->orWhere('id_number', 'like', "%$term%")->orWhere('area', 'like', "%$term%")->orWhere('interest', 'like', "%$term%")
                ->when(strlen($digits) >= 6, fn ($d) => $d->orWhere('phone_digits', 'like', '%'.$digits.'%'))))
            ->orderBy('name');
        $page = $q->paginate(min($request->integer('per_page', 100), 500));
        $active = Client::where('is_active', true);

        return [
            'data' => collect($page->items())->map(fn ($c) => $this->row($c)),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage()],
            'summary' => collect(Client::GROUPS)->map(fn ($label, $g) => ['group' => $g, 'label' => $label, 'count' => (clone $active)->inGroup($g)->count()])->values()
                ->push(['group' => '', 'label' => 'All active', 'count' => (clone $active)->count()]),
            'marketable' => Client::marketable()->count(), 'opted_out' => Client::whereNotNull('opted_out_at')->count(),
        ];
    }

    public function show(Client $client)
    {
        $client->load('properties.deal');

        return $this->row($client) + [
            'notes' => $client->notes, 'interest' => $client->interest, 'consent_recorded_at' => $client->consent_recorded_at?->toIso8601String(),
            'consent_source' => $client->consent_source, 'opt_out_reason' => $client->opt_out_reason,
            'properties' => $client->properties->map(fn ($p) => ['id' => $p->id, 'role' => $p->role, 'property' => $p->property, 'deal_id' => $p->deal_id,
                'registered_on' => $p->registered_on?->toDateString(), 'stage' => $p->deal?->stage?->name]),
            'emails' => EmailLog::with('user:id,name')->where('related_type', Client::class)->where('related_id', $client->id)->latest('created_at')->limit(50)->get()
                ->map(fn ($e) => ['subject' => $e->subject, 'status' => $e->status, 'at' => $e->created_at->toIso8601String(), 'by' => $e->user?->name ?? 'Automatic', 'body' => mb_strimwidth((string) $e->body, 0, 400, '…')]),
        ];
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $existing = $this->book->find($data['id_number'] ?? null, $data['email'] ?? null, $data['phone'] ?? null);
        abort_if($existing && ! $request->boolean('merge'), 409, $existing?->name.' is already in the client database (same ID, email or phone).');
        $client = $existing ?? new Client(['source' => 'manual', 'created_by' => $request->user()->id]);
        $this->fill($client, $data);

        return $this->show($client->fresh());
    }

    public function update(Request $request, Client $client)
    {
        $this->fill($client, $this->validated($request, true));

        return $this->show($client->fresh());
    }

    public function destroy(Request $request, Client $client)
    {
        abort_unless($request->user()->hasRole('admin'), 403, 'Only an administrator can delete a client. Deactivate them instead.');
        $client->delete();

        return response()->noContent();
    }

    /** POST /clients/{id}/properties {property, role, registered_on} — an older sale not captured as a deal. */
    public function addProperty(Request $request, Client $client)
    {
        $d = $request->validate(['property' => ['required', 'string', 'max:255'], 'role' => ['required', Rule::in(['buyer', 'seller'])], 'registered_on' => ['nullable', 'date', 'before_or_equal:today']]);
        $client->properties()->create($d);
        $client->addGroup($d['role']);
        $client->save();

        return $this->show($client->fresh());
    }

    public function removeProperty(Client $client, ClientProperty $property)
    {
        abort_unless($property->client_id === $client->id && ! $property->deal_id, 422, 'Properties from deals are kept in sync with the deal.');
        $property->delete();

        return $this->show($client->fresh());
    }

    /** POST /clients/import {file (CSV), source, group, consent} */
    public function import(Request $request)
    {
        $d = $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:10240'], 'source' => ['nullable', Rule::in(['property24', 'import'])],
            'group' => ['nullable', Rule::in(array_keys(Client::GROUPS))], 'consent' => ['nullable', 'boolean']]);

        return $this->book->importCsv($request->file('file')->getRealPath(), $d['source'] ?? 'import', $d['group'] ?? null, (bool) ($d['consent'] ?? false), $request->user()->id);
    }

    /** GET /clients/import-template — sample CSV (opens in Excel; save as CSV after filling in). */
    public function importTemplate()
    {
        $rows = [
            ['First Name', 'Surname', 'Email Address', 'Contact Number', 'ID Number', 'Suburb', 'Group', 'Birthday', 'Consent', 'Message'],
            ['Thandi', 'Mokoena', 'thandi@example.com', '082 123 4567', '8501015009087', 'Akasia', 'buyer', '1985-01-01', 'yes', 'Looking for a 3-bed house under R1.5m'],
            ['Venter Family Trust', '', 'trustees@example.com', '012 345 6789', 'IT 1234/2015', 'Montana', 'seller', '', 'no', ''],
            ['Sipho', 'Dlamini', 'sipho@example.com', '073 555 0101', '', 'Pretoria North', 'investor', '1979-06-15', 'yes', 'Buy-to-let flats'],
        ];
        $csv = implode("\r\n", array_map(fn ($r) => implode(',', array_map(fn ($v) => preg_match('/[",]/', $v) ? '"'.str_replace('"', '""', $v).'"' : $v, $r)), $rows));

        return response("\xEF\xBB\xBF".$csv, 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="clients-import-sample.csv"']);
    }

    /** POST /clients/sync {leads: portal|all|none} — pull buyers & sellers from every deal, and leads. */
    public function sync(Request $request)
    {
        $d = $request->validate(['leads' => ['nullable', Rule::in(['portal', 'all', 'none'])]]);
        @set_time_limit(300); // a few thousand deals and leads on shared hosting
        $deals = 0;
        $leads = \Illuminate\Support\Facades\DB::transaction(function () use ($d, $request, &$deals) {
            Deal::with(['lead', 'seller', 'listing'])->where('status', '!=', 'lost')->chunk(200, function ($chunk) use (&$deals) {
                foreach ($chunk as $deal) {
                    $this->book->syncDeal($deal);
                    $deals++;
                }
            });

            return ($d['leads'] ?? 'portal') === 'none' ? ['added' => 0, 'updated' => 0] : $this->book->importLeads(($d['leads'] ?? 'portal') === 'portal' ? 'portal' : null, $request->user()->id);
        });

        return ['deals' => $deals, 'leads' => $leads, 'total' => Client::count()];
    }

    /** GET /clients/celebrations?days=30 — birthdays and purchase anniversaries coming up (today first). */
    public function celebrations(Request $request)
    {
        $days = min(max($request->integer('days', 30), 1), 90);
        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $day = now()->startOfDay()->addDays($i);
            foreach ($this->book->birthdays($day) as $c) {
                $age = $c->type === 'individual' ? $day->year - $c->date_of_birth->year : null;
                $out[] = ['type' => 'birthday', 'date' => $day->toDateString(), 'days' => $i, 'client' => $this->row($c), 'label' => 'Birthday'.($age && $age < 120 ? ' ('.$age.')' : ''),
                    'greeted' => $c->birthday_greeted_year === $day->year, 'whatsapp_text' => 'Happy birthday '.$c->firstName().'! Warm wishes from all of us at '.(Setting::current()->company_name ?: 'Morena Properties').'.'];
            }
            foreach ($this->book->anniversaries($day) as $p) {
                $y = $day->year - $p->registered_on->year;
                $out[] = ['type' => 'anniversary', 'date' => $day->toDateString(), 'days' => $i, 'client' => $this->row($p->client),
                    'label' => $y.' year'.($y === 1 ? '' : 's').' since '.$p->property.' registered', 'greeted' => $p->anniversary_greeted_year === $day->year,
                    'whatsapp_text' => 'Hi '.$p->client->firstName().', happy '.$y.'-year anniversary in '.$p->property.'! Thinking of what it is worth today? We would love to do a free valuation. — '.(Setting::current()->company_name ?: 'Morena Properties')];
            }
        }

        return ['data' => $out, 'messages' => ClientBook::messages()];
    }

    public function messages()
    {
        return ['messages' => ClientBook::messages(), 'placeholders' => ['{first_name}', '{name}', '{company}', '{property}', '{years}']];
    }

    public function saveMessages(Request $request)
    {
        $d = $request->validate([
            'birthday_enabled' => ['required', 'boolean'], 'birthday_subject' => ['required', 'string', 'max:200'], 'birthday_body' => ['required', 'string', 'max:5000'],
            'anniversary_enabled' => ['required', 'boolean'], 'anniversary_subject' => ['required', 'string', 'max:200'], 'anniversary_body' => ['required', 'string', 'max:5000'],
        ]);
        Setting::current()->update(['client_messages' => $d]);

        return $this->messages();
    }

    /** POST /clients/messages/test {kind} — send the template to yourself. */
    public function testMessage(Request $request, Mailer $mailer)
    {
        $kind = $request->validate(['kind' => ['required', Rule::in(['birthday', 'anniversary'])]])['kind'];
        $m = ClientBook::messages();
        $vals = ['first_name' => strtok($request->user()->name, ' '), 'name' => $request->user()->name, 'company' => Setting::current()->company_name ?: 'Morena Properties',
            'property' => '12 Example Street, Akasia', 'years' => '3 years'];
        $log = $mailer->send($request->user()->email, '[Test] '.Mailer::fill($m[$kind.'_subject'], $vals), Mailer::fill($m[$kind.'_body'], $vals), null, null, null, ['optOutUrl' => url('/optout/test')]);
        abort_if($log->status === 'failed', 502, 'Could not send: '.$log->error);

        return ['sent_to' => $request->user()->email];
    }

    // ---- Group mailings ------------------------------------------------------------------------

    public function campaigns()
    {
        return ['data' => Campaign::with('creator:id,name')->latest('id')->limit(100)->get()->map(fn ($c) => $this->campaignRow($c))];
    }

    /** GET /clients/audience?groups[]=buyer&area= — how many would receive a mailing. */
    public function audience(Request $request)
    {
        $a = $this->audienceInput($request);

        return ['count' => $this->book->audience($a)->count(), 'sample' => $this->book->audience($a)->limit(5)->pluck('name')];
    }

    public function storeCampaign(Request $request, FileStore $files)
    {
        $d = $request->validate(['subject' => ['required', 'string', 'max:200'], 'body' => ['required', 'string', 'max:20000'],
            'flyer' => ['nullable', 'file', 'mimes:pdf,png,jpg,jpeg,webp', 'max:8192'], 'send' => ['nullable', 'boolean']]);
        $c = Campaign::create(['status' => 'draft', 'subject' => $d['subject'], 'body' => $d['body'], 'audience' => $this->audienceInput($request), 'created_by' => $request->user()->id]);
        if ($request->hasFile('flyer')) {
            $c->update(['attachment_path' => $files->put($request->file('flyer'), 'campaigns'), 'attachment_name' => $request->file('flyer')->getClientOriginalName()]);
        }
        if ($request->boolean('send')) {
            $c = $this->book->queue($c);
        }

        return $this->campaignRow($c->fresh('creator'));
    }

    public function sendCampaign(Campaign $campaign)
    {
        return $this->campaignRow($this->book->queue($campaign)->load('creator'));
    }

    public function showCampaign(Campaign $campaign)
    {
        return $this->campaignRow($campaign->load('creator')) + ['body' => $campaign->body,
            'recipients' => $campaign->recipients()->with('client:id,name')->orderBy('id')->limit(2000)->get()
                ->map(fn ($r) => ['name' => $r->client?->name, 'email' => $r->email, 'status' => $r->status, 'error' => $r->error, 'sent_at' => $r->sent_at?->toIso8601String()])];
    }

    public function destroyCampaign(Campaign $campaign)
    {
        abort_unless($campaign->status === 'draft', 422, 'Only drafts can be deleted.');
        $campaign->delete();

        return response()->noContent();
    }

    // ---- helpers -------------------------------------------------------------------------------

    private function audienceInput(Request $request): array
    {
        $a = $request->validate(['groups' => ['nullable', 'array'], 'groups.*' => [Rule::in(array_keys(Client::GROUPS))], 'area' => ['nullable', 'string', 'max:100'], 'search' => ['nullable', 'string', 'max:100']]);

        return ['groups' => array_values($a['groups'] ?? []), 'area' => $a['area'] ?? null, 'search' => $a['search'] ?? null];
    }

    private function campaignRow(Campaign $c): array
    {
        $a = $c->audience ?? [];

        return ['id' => $c->id, 'subject' => $c->subject, 'status' => $c->status, 'total' => $c->total, 'sent' => $c->sent, 'failed' => $c->failed, 'skipped' => $c->skipped,
            'audience' => $a, 'audience_label' => (collect($a['groups'] ?? [])->map(fn ($g) => Client::GROUPS[$g] ?? $g)->implode(', ') ?: 'All clients').(! empty($a['area']) ? ' in '.$a['area'] : '').(! empty($a['search']) ? ' interested in "'.$a['search'].'"' : ''),
            'attachment' => $c->attachment_name, 'by' => $c->creator?->name, 'created_at' => $c->created_at->toIso8601String(), 'sent_at' => $c->sent_at?->toIso8601String()];
    }

    private function row(Client $c): array
    {
        return [
            'id' => $c->id, 'name' => $c->name, 'type' => $c->type, 'id_number' => $c->id_number, 'phone' => $c->phone, 'email' => $c->email, 'area' => $c->area,
            'date_of_birth' => $c->date_of_birth?->toDateString(), 'groups' => $c->groups ?? [], 'source' => $c->source, 'source_label' => Client::SOURCES[$c->source] ?? $c->source,
            'marketing_consent' => $c->marketing_consent, 'is_active' => $c->is_active, 'opted_out_at' => $c->opted_out_at?->toIso8601String(),
            'can_market' => $c->canMarket(), 'properties_count' => $c->properties_count ?? $c->properties()->count(),
            'last_contacted_at' => $c->last_contacted_at?->toIso8601String(), 'interest' => $c->interest,
        ];
    }

    private function validated(Request $request, bool $partial = false): array
    {
        return $request->validate([
            'name' => [$partial ? 'sometimes' : 'required', 'string', 'max:255'],
            'type' => ['sometimes', Rule::in(['individual', 'company', 'trust'])],
            'id_number' => ['nullable', 'string', 'max:30'], 'phone' => ['nullable', 'string', 'max:30'], 'email' => ['nullable', 'email', 'max:255'],
            'area' => ['nullable', 'string', 'max:255'], 'date_of_birth' => ['nullable', 'date', 'before:today'],
            'groups' => ['sometimes', 'array'], 'groups.*' => [Rule::in(array_keys(Client::GROUPS))],
            'interest' => ['nullable', 'string', 'max:500'], 'notes' => ['nullable', 'string', 'max:5000'],
            'marketing_consent' => ['sometimes', 'boolean'], 'consent_source' => ['nullable', 'string', 'max:60'], 'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    private function fill(Client $client, array $data): void
    {
        if (array_key_exists('marketing_consent', $data)) {
            if ($data['marketing_consent'] && ! $client->marketing_consent) {
                $data['consent_recorded_at'] = now();
                $data['consent_source'] ??= 'Recorded by office';
                $data['opted_out_at'] = null; // they've opted back in
            }
        }
        // Reactivating someone who opted out keeps them on record, but canMarket() stays false until they consent again.
        $client->fill($data)->save();
    }
}
