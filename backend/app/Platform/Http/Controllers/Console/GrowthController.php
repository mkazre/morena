<?php

namespace App\Platform\Http\Controllers\Console;

use App\Platform\Mail\PlatformMessage;
use App\Platform\Models\Announcement;
use App\Platform\Models\Plan;
use App\Platform\Models\PlatformUser;
use App\Platform\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Throwable;

/** Sales leads (website and added by hand), announcements inside workspaces, and emails to agencies. */
class GrowthController extends Base
{
    public const STAGES = ['new' => 'New', 'contacted' => 'Contacted', 'demo' => 'Demo', 'proposal' => 'Proposal', 'won' => 'Won', 'lost' => 'Lost'];

    // ---- leads -------------------------------------------------------------------------------------

    private function lead(object $l, array $names): array
    {
        return ['id' => $l->id, 'kind' => $l->kind, 'name' => $l->name, 'email' => $l->email, 'phone' => $l->phone, 'company' => $l->company, 'message' => $l->message, 'status' => $l->status,
            'data' => collect(json_decode((string) $l->data, true) ?: [])->except('ip'), 'assigned_to' => $l->assigned_to, 'assignee' => $names[$l->assigned_to] ?? null, 'follow_up_on' => $l->follow_up_on ? substr((string) $l->follow_up_on, 0, 10) : null,
            'value' => $l->value_cents !== null ? $l->value_cents / 100 : null, 'source' => $l->source ?: 'website', 'lost_reason' => $l->lost_reason, 'tenant_id' => $l->tenant_id, 'created_at' => self::iso($l->created_at)];
    }

    public function leads()
    {
        $names = $this->names();

        return ['data' => $this->central('platform_leads')->latest('id')->limit(1000)->get()->map(fn ($l) => $this->lead($l, $names)), 'stages' => self::STAGES,
            'team' => PlatformUser::where('is_active', true)->orderBy('name')->get(['id', 'name'])];
    }

    public function leadShow(int $id)
    {
        $names = $this->names();
        $l = $this->central('platform_leads')->where('id', $id)->first();
        abort_unless($l, 404);

        return ['lead' => $this->lead($l, $names), 'stages' => self::STAGES, 'team' => PlatformUser::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'tenant' => $l->tenant_id ? Tenant::find($l->tenant_id)?->only(['id', 'name']) : null,
            'notes' => $this->central('platform_lead_notes')->where('lead_id', $id)->latest('id')->get()->map(fn ($n) => ['id' => $n->id, 'kind' => $n->kind, 'body' => $n->body, 'by' => $names[$n->platform_user_id] ?? '—', 'at' => self::iso($n->created_at)])];
    }

    private function leadRules(bool $new): array
    {
        return ['name' => [$new ? 'required' : 'sometimes', 'nullable', 'string', 'max:120'], 'email' => [$new ? 'required' : 'sometimes', 'required', 'email', 'max:190'], 'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'company' => ['sometimes', 'nullable', 'string', 'max:160'], 'message' => ['sometimes', 'nullable', 'string', 'max:4000'], 'status' => ['sometimes', Rule::in(array_keys(self::STAGES))],
            'assigned_to' => ['sometimes', 'nullable', Rule::exists('central.platform_users', 'id')], 'follow_up_on' => ['sometimes', 'nullable', 'date'], 'value' => ['sometimes', 'nullable', 'numeric', 'between:0,10000000'],
            'source' => ['sometimes', 'nullable', 'string', 'max:60'], 'lost_reason' => ['sometimes', 'nullable', 'string', 'max:190']];
    }

    private function columns(array $d): array
    {
        if (array_key_exists('value', $d)) {
            $d['value_cents'] = $d['value'] === null ? null : (int) round($d['value'] * 100);
            unset($d['value']);
        }

        return $d;
    }

    public function leadStore(Request $request)
    {
        $this->allow('leads');
        $d = $request->validate($this->leadRules(true));
        $id = $this->central('platform_leads')->insertGetId(['email' => strtolower($d['email']), 'kind' => 'manual', 'source' => ($d['source'] ?? null) ?: 'added by hand', 'created_at' => now(), 'updated_at' => now()] + $this->columns($d) + ['status' => 'new']);
        $this->audit('lead', 'Lead added: '.($d['company'] ?? $d['email']));

        return $this->leadShow($id);
    }

    public function leadUpdate(Request $request, int $id)
    {
        $this->allow('leads');
        $d = $request->validate($this->leadRules(false));
        $row = $this->central('platform_leads')->where('id', $id);
        $was = $row->first();
        abort_unless($was, 404);
        $row->update($this->columns($d) + ['updated_at' => now()]);
        $say = [];
        if (isset($d['status']) && $d['status'] !== $was->status) {
            $say[] = 'Moved to '.self::STAGES[$d['status']].(! empty($d['lost_reason']) ? ': '.$d['lost_reason'] : '');
        }
        if (array_key_exists('assigned_to', $d) && (int) $d['assigned_to'] !== (int) $was->assigned_to) {
            $say[] = $d['assigned_to'] ? 'Assigned to '.($this->names()[$d['assigned_to']] ?? '') : 'No longer assigned';
        }
        foreach ($say as $body) {
            $this->note($id, 'system', $body);
        }

        return $this->leadShow($id);
    }

    private function note(int $lead, string $kind, string $body): void
    {
        $this->central('platform_lead_notes')->insert(['lead_id' => $lead, 'platform_user_id' => $this->me()->id, 'kind' => $kind, 'body' => $body, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function leadNote(Request $request, int $id)
    {
        $this->allow('leads');
        $d = $request->validate(['body' => ['required', 'string', 'max:4000'], 'kind' => ['nullable', Rule::in(['note', 'call', 'email', 'meeting'])]]);
        abort_unless($this->central('platform_leads')->where('id', $id)->exists(), 404);
        $this->note($id, $d['kind'] ?? 'note', $d['body']);

        return $this->leadShow($id);
    }

    public function leadDelete(int $id)
    {
        $this->allow('leads');
        $l = $this->central('platform_leads')->where('id', $id)->first();
        abort_unless($l, 404);
        $this->central('platform_leads')->where('id', $id)->delete();
        $this->audit('lead', 'Lead deleted: '.($l->company ?: $l->email));

        return ['ok' => true];
    }

    // ---- announcements -------------------------------------------------------------------------------

    private function audienceRules(): array
    {
        return ['audience' => ['nullable', 'array'], 'audience.plans' => ['array'], 'audience.plans.*' => [Rule::exists('central.plans', 'key')],
            'audience.statuses' => ['array'], 'audience.statuses.*' => [Rule::in(Tenant::OPEN)],
            'link_url' => ['nullable', 'url:http,https', 'max:250'], 'link_text' => ['nullable', 'string', 'max:60']];
    }

    public function messages()
    {
        $names = $this->names();

        return ['announcements' => Announcement::latest('id')->limit(200)->get()->map(fn ($a) => $a->only(['id', 'title', 'body', 'tone', 'link_url', 'link_text', 'audience', 'is_active'])
            + ['state' => $a->state(), 'starts_at' => self::iso($a->starts_at), 'ends_at' => self::iso($a->ends_at), 'by' => $names[$a->created_by] ?? null, 'reach' => Announcement::tenants($a->audience)->count(), 'at' => self::iso($a->created_at)]),
            'broadcasts' => $this->central('platform_broadcasts')->latest('id')->limit(100)->get()->map(fn ($b) => ['id' => $b->id, 'subject' => $b->subject, 'body' => $b->body, 'recipients' => $b->recipients, 'by' => $names[$b->created_by] ?? null, 'at' => self::iso($b->created_at)]),
            'plans' => Plan::orderBy('sort')->get(['key', 'name']), 'statuses' => Tenant::OPEN];
    }

    /** GET messages/reach — how many agencies an audience has. */
    public function reach(Request $request)
    {
        $d = $request->validate(['plans' => ['nullable', 'string'], 'statuses' => ['nullable', 'string']]);
        $split = fn ($v) => array_values(array_filter(explode(',', (string) $v)));

        return ['reach' => Announcement::tenants(['plans' => $split($d['plans'] ?? ''), 'statuses' => array_intersect($split($d['statuses'] ?? ''), Tenant::OPEN)])->count()];
    }

    public function saveAnnouncement(Request $request, ?int $id = null)
    {
        $this->allow('comms');
        $d = $request->validate(['title' => ['required', 'string', 'max:120'], 'body' => ['nullable', 'string', 'max:1000'], 'tone' => ['required', Rule::in(['info', 'success', 'warning'])],
            'starts_at' => ['nullable', 'date'], 'ends_at' => ['nullable', 'date', 'after:starts_at'], 'is_active' => ['boolean']] + $this->audienceRules());
        foreach (['starts_at', 'ends_at'] as $k) {
            $d[$k] = self::moment($d[$k] ?? null);
        }
        $a = $id ? tap(Announcement::findOrFail($id))->update($d) : Announcement::create($d + ['created_by' => $this->me()->id]);
        $this->audit('announcement', 'Announcement '.($id ? 'changed' : 'made').': '.$a->title);

        return $this->messages();
    }

    public function deleteAnnouncement(int $id)
    {
        $this->allow('comms');
        $a = Announcement::findOrFail($id);
        $a->delete();
        $this->audit('announcement', 'Announcement deleted: '.$a->title);

        return $this->messages();
    }

    /** Email the billing contact of every agency in the audience (queued), or only yourself as a test. */
    public function broadcast(Request $request)
    {
        $this->allow('comms');
        $d = $request->validate(['subject' => ['required', 'string', 'max:150'], 'body' => ['required', 'string', 'max:6000'], 'test' => ['nullable', 'boolean']] + $this->audienceRules());
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R{2,}|\R/', $d['body']))));
        $mail = fn () => new PlatformMessage($d['subject'], $d['subject'], $lines, $d['link_url'] ?? null, ($d['link_text'] ?? null) ?: 'Read more');
        if ($request->boolean('test')) {
            try {
                Mail::to($this->me()->email)->send($mail());
            } catch (Throwable $e) {
                report($e);
                abort(422, 'The test could not be sent: '.mb_substr($e->getMessage(), 0, 200));
            }

            return ['message' => 'Test sent to '.$this->me()->email];
        }
        $emails = Announcement::tenants($d['audience'] ?? null)->whereNotNull('email')->pluck('email')->map(fn ($e) => strtolower($e))->unique();
        abort_if($emails->isEmpty(), 422, 'No agency matches that audience.');
        foreach ($emails as $e) {
            Mail::to($e)->queue($mail());
        }
        $this->central('platform_broadcasts')->insert(['subject' => $d['subject'], 'body' => $d['body'], 'link_url' => $d['link_url'] ?? null, 'link_text' => $d['link_text'] ?? null,
            'audience' => json_encode($d['audience'] ?? null), 'recipients' => $emails->count(), 'created_by' => $this->me()->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->audit('broadcast', 'Email to '.$emails->count().' agencies: '.$d['subject']);

        return $this->messages() + ['message' => 'Sending to '.$emails->count().' agenc'.($emails->count() === 1 ? 'y' : 'ies')];
    }
}
