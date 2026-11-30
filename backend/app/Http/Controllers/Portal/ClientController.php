<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\ApplicationFile;
use App\Models\BankSubmission;
use App\Models\PipelineStage;
use App\Models\User;
use App\Services\Bonds\Applications;
use App\Services\FileStore;
use Illuminate\Http\Request;

/** The signed-in client's side of the portal: their applications, progress, documents, offers and messages. */
class ClientController extends Controller
{
    public function __construct(private Applications $apps) {}

    public static function me(User $user): array
    {
        $user->loadMissing('clientProfile.type');
        $p = $user->clientProfile;

        return ['user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'phone' => $p?->phone ?? $user->phone,
            'client_type' => $p?->client_type, 'client_type_name' => $p?->type?->name, 'is_partner' => (bool) $p?->type?->is_partner, 'is_business' => (bool) $p?->type?->is_business,
            'organisation' => $p?->organisation, 'registration_number' => $p?->registration_number, 'ppra_number' => $p?->ppra_number,
            'email_updates' => (bool) ($p?->email_updates ?? true), 'marketing_consent' => (bool) $p?->marketing_consent, 'verified' => (bool) $user->email_verified_at]];
    }

    public function show(Request $request)
    {
        return self::me($request->user());
    }

    /** PUT client/profile */
    public function update(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'], 'phone' => ['sometimes', 'string', 'max:30', 'regex:/^[+0-9 ()-]{9,}$/'],
            'organisation' => ['sometimes', 'nullable', 'string', 'max:160'], 'registration_number' => ['sometimes', 'nullable', 'string', 'max:60'],
            'ppra_number' => ['sometimes', 'nullable', 'string', 'max:40'], 'email_updates' => ['sometimes', 'boolean'], 'marketing_consent' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['name'])) {
            $user->update(['name' => $data['name']]);
        }
        $user->clientProfile()->updateOrCreate(['user_id' => $user->id], collect($data)->except('name')->all() + ['client_type' => $user->clientProfile?->client_type ?? 'individual']);
        if (isset($data['phone'])) {
            $user->update(['phone' => $data['phone']]);
        }

        return self::me($user->fresh());
    }

    /** GET client/applications — submitted ones with their progress, and unfinished drafts. */
    public function index(Request $request)
    {
        $stages = PipelineStage::ordered()->where('client_visible', true)->get();
        $apps = $request->user()->applications()->with(['service', 'deal.stage', 'deal.bankSubmissions', 'documents', 'consultant.user', 'messages'])->latest('updated_at')->get();

        return ['data' => $apps->map(function (Application $a) use ($stages) {
            $pos = $a->deal?->stage?->position;
            $done = $pos === null ? 0 : $stages->where('position', '<=', $pos)->count();

            return ['id' => $a->id, 'reference' => $a->reference, 'service' => $a->service->name, 'service_slug' => $a->service->slug, 'icon' => $a->service->icon,
                'status' => $a->currentStatus(), 'status_label' => Application::STATUSES[$a->currentStatus()] ?? '', 'applicant' => $a->applicantLabel(),
                'stage' => $a->deal?->stage ? ($a->deal->stage->client_label ?: $a->deal->stage->name) : null,
                'progress' => $a->deal?->status === 'closed' ? 100 : ($stages->count() ? (int) round(100 * $done / $stages->count()) : 0),
                'documents_open' => $a->documents->filter(fn ($d) => $d->open() && $d->required)->count(),
                'unread' => $a->messages->where('from_client', false)->whereNull('read_at')->count(),
                'consultant' => $a->consultant?->user?->name, 'submitted_at' => $a->submitted_at?->toIso8601String(), 'updated_at' => $a->updated_at?->toIso8601String()];
        })->values()];
    }

    private function mine(Request $request, string $ref): Application
    {
        return $request->user()->applications()->where('reference', $ref)->whereNotNull('submitted_at')->firstOrFail();
    }

    /** GET client/applications/{ref} — everything the client sees about one application. */
    public function application(Request $request, string $ref)
    {
        $a = $this->mine($request, $ref);
        $a->messages()->where('from_client', false)->whereNull('read_at')->update(['read_at' => now()]);

        return self::view($a->fresh());
    }

    public static function view(Application $a): array
    {
        $a->loadMissing(['service.fields', 'deal.stage', 'deal.stageHistory', 'deal.bankSubmissions.bank', 'deal.acceptedBank', 'documents.files', 'documents.serviceDocument', 'consultant.user', 'messages.user']);
        $deal = $a->deal;
        $stages = PipelineStage::ordered()->get();
        $pos = $deal?->stage?->position ?? -1;
        $closed = $deal?->status === 'closed';
        $reached = $deal ? $deal->stageHistory->groupBy('pipeline_stage_id')->map(fn ($h) => $h->min('entered_at')) : collect();
        $tracker = $stages->where('client_visible', true)->values()->map(fn ($s) => [
            'label' => $s->client_label ?: $s->name, 'description' => $s->client_description,
            'state' => $closed || $s->position < $pos ? 'done' : ($s->position === $pos ? 'current' : 'todo'),
            'at' => isset($reached[$s->id]) ? \Illuminate\Support\Carbon::parse($reached[$s->id])->toIso8601String() : null,
        ]);
        $labels = $a->service->fields->keyBy('key');
        $answers = collect($a->answers ?? [])->map(fn ($v, $k) => ['label' => $labels[$k]->label ?? $k, 'section' => $labels[$k]->section ?? null,
            'value' => self::answerText($labels[$k] ?? null, $v)])->filter(fn ($x) => $x['value'] !== '')->values();
        $subs = $deal ? $deal->bankSubmissions->where('client_visible', true) : collect();

        return [
            'id' => $a->id, 'reference' => $a->reference, 'service' => PortalController::serviceCard($a->service), 'status' => $a->currentStatus(),
            'status_label' => Application::STATUSES[$a->currentStatus()] ?? '', 'applicant' => $a->applicantLabel(),
            'submitted_at' => $a->submitted_at?->toIso8601String(), 'stage' => $deal?->stage ? ($deal->stage->client_label ?: $deal->stage->name) : null,
            'stage_description' => $deal?->stage?->client_description, 'tracker' => $tracker,
            'loan_amount' => $deal?->loan_amount !== null ? (float) $deal->loan_amount : null, 'approved_amount' => $deal?->approved_amount !== null ? (float) $deal->approved_amount : null,
            'accepted_bank' => $deal?->acceptedBank?->name,
            'consultant' => $a->consultant?->user ? ['name' => $a->consultant->user->name, 'email' => $a->consultant->user->email, 'phone' => $a->consultant->user->phone,
                'photo' => '/api/v1/users/'.$a->consultant->user->id.'/photo'] : null,
            'documents' => $a->documents->map(fn ($d) => PortalController::docView($d))->values(),
            'banks' => ['submitted' => $subs->count(), 'approved' => $subs->whereIn('status', ['approved', 'accepted'])->count(), 'declined' => $subs->where('status', 'declined')->count()],
            'offers' => $subs->whereIn('status', ['approved', 'accepted'])->values()->map(fn (BankSubmission $s) => ['id' => $s->id, 'bank' => $s->bank->name, 'color' => $s->bank->color,
                'status' => $s->status, 'approved_amount' => (float) $s->approved_amount, 'interest_rate' => $s->interest_rate !== null ? (float) $s->interest_rate : null,
                'prime_offset' => $s->prime_offset !== null ? (float) $s->prime_offset : null, 'term_months' => $s->term_months,
                'monthly_instalment' => $s->monthly_instalment !== null ? (float) $s->monthly_instalment : null, 'conditions' => $s->conditions,
                'decided_at' => $s->decided_at?->toIso8601String()]),
            'messages' => $a->messages->map(fn ($m) => ['id' => $m->id, 'from_client' => $m->from_client, 'name' => $m->from_client ? 'You' : ($m->user?->name ?? 'Mackenzie Bonds'),
                'body' => $m->body, 'at' => $m->created_at?->toIso8601String()])->values(),
            'answers' => $answers, 'can_withdraw' => in_array($a->currentStatus(), ['submitted', 'in_progress'], true),
        ];
    }

    private static function answerText($field, $v): string
    {
        if (is_array($v)) {
            return implode(', ', $v);
        }
        if ($field && $field->type === 'money' && is_numeric($v)) {
            return 'R '.number_format((float) $v, 0, '.', ' ');
        }
        if ($field && $field->type === 'consultant') {
            return (string) (\App\Models\Staff::with('user')->find($v)?->user?->name ?? '');
        }

        return (string) $v;
    }

    /** POST client/drafts/{id}/submit {consents} — sends a draft in (it may have been started before signing in). */
    public function submit(Request $request, int $id)
    {
        $app = PortalController::draft($request, $id);
        $consents = $request->validate(['consents' => ['required', 'array']])['consents'];

        return self::view($this->apps->submit($app, $request->user(), $consents));
    }

    /** POST client/drafts/{id}/claim — a draft made before signing in becomes the client's (still a draft). */
    public function claim(Request $request, int $id)
    {
        $app = PortalController::draft($request, $id);
        $app->forceFill(['user_id' => $request->user()->id, 'draft_token' => null, 'client_type' => $request->user()->clientProfile?->client_type ?? $app->client_type])->save();
        $app->syncDocuments();

        return PortalController::draftView($app->fresh());
    }

    /** POST client/applications/{ref}/documents/{doc}/files */
    public function upload(Request $request, string $ref, int $doc)
    {
        $a = $this->mine($request, $ref);
        $d = $a->documents()->findOrFail($doc);
        $out = PortalController::store($request, $d, $request->user());
        $this->apps->notifyStaff($a, $a->consultant, $a->reference.': '.$d->name.' uploaded', $a->applicantLabel().' uploaded a document in the client portal.');

        return $out;
    }

    /** DELETE client/applications/{ref}/files/{file} */
    public function deleteFile(Request $request, string $ref, int $file)
    {
        $a = $this->mine($request, $ref);

        return PortalController::removeFile(ApplicationFile::whereHas('document', fn ($q) => $q->where('application_id', $a->id))->findOrFail($file));
    }

    /** GET client/applications/{ref}/files/{file} — the client opens their own upload. */
    public function file(Request $request, string $ref, int $file)
    {
        $a = $this->mine($request, $ref);
        $f = ApplicationFile::whereHas('document', fn ($q) => $q->where('application_id', $a->id))->findOrFail($file);

        return FileStore::serve($f->path, $f->mime, $f->original_name, true, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** POST client/applications/{ref}/messages {body} */
    public function message(Request $request, string $ref)
    {
        $a = $this->mine($request, $ref);
        $body = $request->validate(['body' => ['required', 'string', 'max:3000']])['body'];
        $a->messages()->create(['user_id' => $request->user()->id, 'from_client' => true, 'body' => $body, 'created_at' => now()]);
        $this->apps->notifyStaff($a, $a->consultant, $a->reference.': message from '.$request->user()->name, mb_strimwidth($body, 0, 140, '…'));
        if ($a->deal) {
            app(\App\Services\DealService::class)->log($a->deal, $request->user(), 'Client message: '.mb_strimwidth($body, 0, 200, '…'));
        }

        return self::view($a->fresh());
    }

    /** POST client/applications/{ref}/offers/{id}/interest — "I'd like to accept this offer": tells the consultant. */
    public function offerInterest(Request $request, string $ref, int $id)
    {
        $a = $this->mine($request, $ref);
        $s = BankSubmission::where('deal_id', $a->deal_id)->where('client_visible', true)->whereIn('status', ['approved', 'accepted'])->findOrFail($id);
        $text = 'I would like to accept the offer from '.$s->bank->name.' (R '.number_format((float) $s->approved_amount, 0, '.', ' ').'). Please go ahead.';
        $a->messages()->create(['user_id' => $request->user()->id, 'from_client' => true, 'body' => $text, 'created_at' => now()]);
        $this->apps->notifyStaff($a, $a->consultant, $a->reference.': the client wants to accept the '.$s->bank->name.' offer', null);

        return self::view($a->fresh());
    }

    /** POST client/applications/{ref}/withdraw {reason} */
    public function withdraw(Request $request, string $ref)
    {
        $a = $this->mine($request, $ref);
        abort_unless(in_array($a->currentStatus(), ['submitted', 'in_progress'], true), 422, 'This application can no longer be withdrawn here — please speak to your consultant.');
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:500']])['reason'] ?? null;
        if ($a->deal) {
            $a->deal->update(['status' => 'lost', 'lost_reason' => 'buyer_withdrew']);
            app(\App\Services\DealService::class)->log($a->deal, $request->user(), 'Withdrawn by the client in the portal'.($reason ? ': '.$reason : ''));
        }
        $a->forceFill(['status' => 'withdrawn'])->save();
        $this->apps->notifyStaff($a, $a->consultant, $a->reference.' withdrawn by the client', $reason);

        return self::view($a->fresh());
    }

    /** DELETE client/drafts/{id} — an unfinished application the client no longer wants. */
    public function deleteDraft(Request $request, int $id)
    {
        PortalController::purge(PortalController::draft($request, $id));

        return response()->noContent();
    }
}
