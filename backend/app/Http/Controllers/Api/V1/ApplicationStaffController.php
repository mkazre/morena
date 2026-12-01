<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\PortalController;
use App\Models\Application;
use App\Models\ApplicationDocument;
use App\Models\ApplicationFile;
use App\Models\Bank;
use App\Models\BankSubmission;
use App\Models\Deal;
use App\Models\PipelineStage;
use App\Services\Bonds\Applications;
use App\Services\DealService;
use App\Services\FileStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Staff side of client applications: the inbox, the application on a deal (answers, documents, messages), and the
 * bank submissions with their offers. Consultants see only their own; managers their branch; admins everything.
 */
class ApplicationStaffController extends Controller
{
    public function __construct(private Applications $apps, private DealService $deals) {}

    /** Applications this person may see. */
    private function scoped(Request $request)
    {
        $user = $request->user();
        $q = Application::query()->whereNotNull('submitted_at');
        if ($user->hasRole('admin')) {
            return $q;
        }
        if ($user->hasRole('branch_manager')) {
            return $q->whereHas('deal', fn ($d) => $d->where('branch_id', $user->branch_id));
        }
        $sid = $user->staff?->id ?? 0;

        return $q->where(fn ($w) => $w->where('consultant_id', $sid)->orWhereHas('deal', fn ($d) => $d->where('selling_agent_id', $sid)));
    }

    private function dealApp(Request $request, Deal $deal): Application
    {
        abort_unless(DealController::scoped($request)->whereKey($deal->id)->exists(), 404);

        return $deal->application()->firstOr(fn () => abort(404, 'This deal did not come from the client portal.'));
    }

    private function own(Request $request, Application $a): Application
    {
        abort_unless($this->scoped($request)->whereKey($a->id)->exists(), 404);

        return $a;
    }

    /** GET applications — the inbox. Filters: status, service_id, search, open_docs=1 */
    public function index(Request $request)
    {
        $q = $this->scoped($request)->with(['service', 'deal.stage', 'consultant.user', 'documents', 'messages', 'user.clientProfile.type'])
            ->when($request->filled('service_id'), fn ($q) => $q->where('service_id', $request->integer('service_id')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $s = '%'.trim((string) $request->string('search')).'%';
                $q->where(fn ($w) => $w->where('reference', 'like', $s)->orWhere('applicant_name', 'like', $s)->orWhere('applicant_email', 'like', $s));
            })
            ->latest('submitted_at');
        $rows = $q->limit(500)->get()->map(fn (Application $a) => [
            'id' => $a->id, 'reference' => $a->reference, 'deal_id' => $a->deal_id, 'service' => $a->service->name, 'applicant' => $a->applicantLabel(),
            'email' => $a->applicant_email, 'phone' => $a->applicant_phone, 'client_type' => $a->user?->clientProfile?->type?->name,
            'via' => $a->user?->clientProfile?->type?->is_partner ? ($a->user->clientProfile->organisation ?: $a->user->name) : null,
            'status' => $a->currentStatus(), 'status_label' => Application::STATUSES[$a->currentStatus()] ?? '', 'stage' => $a->deal?->stage?->name,
            'consultant' => $a->consultant?->user?->name, 'submitted_at' => $a->submitted_at?->toIso8601String(),
            'to_check' => $a->documents->where('status', 'uploaded')->count(),
            'outstanding' => $a->documents->filter(fn ($d) => $d->open() && $d->required)->count(),
            'unread' => $a->messages->where('from_client', true)->whereNull('read_at')->count(),
        ]);
        if ($request->filled('status')) {
            $rows = $rows->where('status', (string) $request->string('status'));
        }
        if ($request->boolean('attention')) {
            $rows = $rows->filter(fn ($r) => $r['to_check'] || $r['unread']);
        }

        return ['data' => $rows->values(), 'statuses' => Application::STATUSES];
    }

    /** GET deals/{deal}/application — everything for the deal page's "Client application" panel. */
    public function forDeal(Request $request, Deal $deal)
    {
        $a = $this->dealApp($request, $deal);
        $a->messages()->where('from_client', true)->whereNull('read_at')->update(['read_at' => now()]);

        return $this->panel($a->fresh());
    }

    private function panel(Application $a): array
    {
        $a->load(['service.fields', 'documents.files', 'documents.serviceDocument', 'messages.user', 'user.clientProfile.type', 'deal.bankSubmissions.bank', 'deal.acceptedBank']);
        $view = \App\Http\Controllers\Portal\ClientController::view($a);

        return [
            'id' => $a->id, 'reference' => $a->reference, 'service' => $a->service->name, 'status' => $view['status'], 'status_label' => $view['status_label'],
            'submitted_at' => $view['submitted_at'], 'answers' => $view['answers'],
            'consultant' => $a->consultant?->user?->name, 'invited' => (bool) $a->invite_id, 'messages' => $view['messages'], 'consents' => $a->consents,
            'client' => $a->user ? ['name' => $a->user->name, 'email' => $a->user->email, 'phone' => $a->user->clientProfile?->phone, 'type' => $a->user->clientProfile?->type?->name,
                'organisation' => $a->user->clientProfile?->organisation, 'partner' => (bool) $a->user->clientProfile?->type?->is_partner] : null,
            'documents' => $a->documents->map(fn ($d) => PortalController::docView($d, true))->values(),
            'submissions' => $this->submissions($a->deal),
            'banks' => Bank::ordered()->where('active', true)->get(['id', 'name', 'color']),
            'statuses' => BankSubmission::STATUSES,
        ];
    }

    private function submissions(?Deal $deal): array
    {
        return $deal ? $deal->bankSubmissions->map(fn (BankSubmission $s) => [
            'id' => $s->id, 'bank_id' => $s->bank_id, 'bank' => $s->bank->name, 'color' => $s->bank->color, 'reference' => $s->reference, 'status' => $s->status,
            'status_label' => BankSubmission::STATUSES[$s->status] ?? $s->status, 'amount_requested' => $s->amount_requested !== null ? (float) $s->amount_requested : null,
            'approved_amount' => $s->approved_amount !== null ? (float) $s->approved_amount : null, 'interest_rate' => $s->interest_rate !== null ? (float) $s->interest_rate : null,
            'prime_offset' => $s->prime_offset !== null ? (float) $s->prime_offset : null, 'term_months' => $s->term_months,
            'monthly_instalment' => $s->monthly_instalment !== null ? (float) $s->monthly_instalment : null, 'conditions' => $s->conditions,
            'decline_reason' => $s->decline_reason, 'client_visible' => $s->client_visible, 'submitted_at' => $s->submitted_at?->toIso8601String(),
            'decided_at' => $s->decided_at?->toIso8601String(), 'accepted' => $deal->accepted_bank_id === $s->bank_id && $s->status === 'accepted',
        ])->values()->all() : [];
    }

    /** GET applications/files/{file} — open an uploaded file (inline). */
    public function file(Request $request, ApplicationFile $file)
    {
        $this->own($request, $file->document->application);

        return FileStore::serve($file->path, $file->mime, $file->original_name, true, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** PUT applications/documents/{doc} {status: accepted|rejected|waived|outstanding, note} */
    public function review(Request $request, ApplicationDocument $doc)
    {
        $a = $this->own($request, $doc->application);
        $data = $request->validate(['status' => ['required', Rule::in(['accepted', 'rejected', 'waived', 'outstanding'])], 'note' => ['nullable', 'string', 'max:500']]);
        abort_if($data['status'] === 'rejected' && empty($data['note']), 422, 'Tell the client what is wrong, so they can fix it.');
        abort_if($data['status'] === 'accepted' && ! $doc->files()->exists(), 422, 'Nothing has been uploaded yet.');
        $doc->update(['status' => $data['status'], 'review_note' => $data['note'] ?? null, 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
        if ($a->deal) {
            $this->deals->log($a->deal, $request->user(), $doc->name.': '.(ApplicationDocument::STATUSES[$data['status']] ?? $data['status']).(! empty($data['note']) ? ' — '.$data['note'] : ''));
        }
        $this->apps->documentReviewed($doc->fresh('application'));
        \App\Services\Bonds\Workload::responded($a);

        return $this->panel($a->fresh());
    }

    /** POST applications/{app}/documents {name, description, due_on, required} — ask the client for one more document. */
    public function request(Request $request, Application $application)
    {
        $a = $this->own($request, $application);
        $data = $request->validate(['name' => ['required', 'string', 'max:160'], 'description' => ['nullable', 'string', 'max:500'], 'due_on' => ['nullable', 'date', 'after_or_equal:today'], 'required' => ['sometimes', 'boolean']]);
        $doc = $a->documents()->create($data + ['requested_by' => $request->user()->id, 'required' => $data['required'] ?? true, 'position' => (int) $a->documents()->max('position') + 1]);
        $this->apps->documentRequested($doc->fresh('application'));
        \App\Services\Bonds\Workload::responded($a);
        if ($a->deal) {
            $this->deals->log($a->deal, $request->user(), 'Asked the client for: '.$doc->name);
        }

        return $this->panel($a->fresh());
    }

    /** DELETE applications/documents/{doc} — remove a document the consultant asked for by mistake (no files yet). */
    public function removeRequest(Request $request, ApplicationDocument $doc)
    {
        $a = $this->own($request, $doc->application);
        abort_if($doc->files()->exists(), 422, 'The client already uploaded something — mark it "not needed" instead.');
        $doc->delete();

        return $this->panel($a->fresh());
    }

    /** POST applications/{app}/messages {body} */
    public function message(Request $request, Application $application)
    {
        $a = $this->own($request, $application);
        $body = $request->validate(['body' => ['required', 'string', 'max:3000']])['body'];
        $a->messages()->create(['user_id' => $request->user()->id, 'from_client' => false, 'body' => $body, 'created_at' => now()]);
        $this->apps->consultantMessage($a, $body, $request->user());
        \App\Services\Bonds\Workload::responded($a);

        return $this->panel($a->fresh());
    }

    // ---- bank submissions -----------------------------------------------------------------------------------------

    private function submissionRules(bool $new): array
    {
        return [
            'bank_id' => [$new ? 'required' : 'sometimes', Rule::exists('banks', 'id')], 'reference' => ['nullable', 'string', 'max:60'],
            'status' => ['sometimes', Rule::in(array_keys(BankSubmission::STATUSES))], 'amount_requested' => ['nullable', 'numeric', 'min:0'],
            'approved_amount' => ['nullable', 'numeric', 'min:0'], 'interest_rate' => ['nullable', 'numeric', 'between:0,40'], 'prime_offset' => ['nullable', 'numeric', 'between:-10,10'],
            'term_months' => ['nullable', 'integer', 'between:12,480'], 'monthly_instalment' => ['nullable', 'numeric', 'min:0'], 'conditions' => ['nullable', 'string', 'max:2000'],
            'decline_reason' => ['nullable', 'string', 'max:255'], 'client_visible' => ['sometimes', 'boolean'], 'submitted_at' => ['nullable', 'date'],
        ];
    }

    /** GET deals/{deal}/submissions (for deals not from the portal too) */
    public function listSubmissions(Request $request, Deal $deal)
    {
        abort_unless(DealController::scoped($request)->whereKey($deal->id)->exists(), 404);

        return ['data' => $this->submissions($deal->load('bankSubmissions.bank')), 'banks' => Bank::ordered()->where('active', true)->get(['id', 'name', 'color']), 'statuses' => BankSubmission::STATUSES,
            'deal' => ['loan_amount' => $deal->loan_amount !== null ? (float) $deal->loan_amount : null, 'approved_amount' => $deal->approved_amount !== null ? (float) $deal->approved_amount : null,
                'accepted_bank' => $deal->acceptedBank?->name, 'purchase_price' => $deal->purchase_price !== null ? (float) $deal->purchase_price : null]];
    }

    /** POST deals/{deal}/submissions — submit to one or more banks at once: {bank_ids: [...], amount_requested, reference} */
    public function submit(Request $request, Deal $deal)
    {
        abort_unless(DealController::scoped($request)->whereKey($deal->id)->exists(), 404);
        $data = $request->validate(['bank_ids' => ['required', 'array', 'min:1'], 'bank_ids.*' => [Rule::exists('banks', 'id')], 'amount_requested' => ['nullable', 'numeric', 'min:0'], 'reference' => ['nullable', 'string', 'max:60']]);
        DB::transaction(function () use ($deal, $data, $request) {
            foreach (array_unique($data['bank_ids']) as $bankId) {
                $deal->bankSubmissions()->create(['bank_id' => $bankId, 'reference' => $data['reference'] ?? null, 'status' => 'submitted',
                    'amount_requested' => $data['amount_requested'] ?? $deal->loan_amount, 'submitted_at' => now(), 'created_by' => $request->user()->id]);
            }
            $names = Bank::whereIn('id', $data['bank_ids'])->pluck('name')->implode(', ');
            $this->deals->log($deal, $request->user(), 'Submitted to '.$names);
            $this->moveAtLeast($deal, 'Submitted to banks', $request);
        });
        \App\Services\Bonds\Workload::responded($deal->application);

        return $this->listSubmissions($request, $deal->fresh());
    }

    /** PUT submissions/{submission} — record the bank's answer. Approval moves the deal to "Loan amount approved". */
    public function updateSubmission(Request $request, BankSubmission $submission)
    {
        $deal = $submission->deal;
        abort_unless(DealController::scoped($request)->whereKey($deal->id)->exists(), 404);
        $data = $request->validate($this->submissionRules(false));
        $was = $submission->status;
        DB::transaction(function () use ($submission, $data, $deal, $request, $was) {
            if (isset($data['status']) && $data['status'] !== $was && in_array($data['status'], ['approved', 'declined'], true)) {
                $data['decided_at'] ??= now();
            }
            if (($data['status'] ?? $was) === 'approved' && empty($data['approved_amount'] ?? $submission->approved_amount)) {
                abort(422, 'Enter the amount the bank approved.');
            }
            if (($data['status'] ?? null) === 'accepted') {
                abort(422, 'Use "Accept this offer" to accept an offer.');
            }
            $submission->update($data);
            $bank = $submission->bank->name;
            if (isset($data['status']) && $data['status'] !== $was) {
                $this->deals->log($deal, $request->user(), $bank.': '.BankSubmission::STATUSES[$data['status']].($data['status'] === 'approved' ? ' — R'.number_format((float) $submission->approved_amount) : '')
                    .($data['status'] === 'declined' && $submission->decline_reason ? ' — '.$submission->decline_reason : ''));
                if ($data['status'] === 'approved') {
                    $this->moveAtLeast($deal, 'Loan amount approved', $request);
                    if ($deal->application && $submission->client_visible) {
                        $this->apps->offerReceived($deal->application, $bank);
                    }
                }
                if ($data['status'] === 'declined' && $deal->bankSubmissions()->whereNotIn('status', ['declined', 'withdrawn'])->doesntExist()) {
                    app(\App\Services\Notifier::class)->send($request->user(), 'application', 'Every bank has declined '.$deal->property_title,
                        'Resubmit to another bank, or mark the deal lost (bond declined).', '/sales/DealDetail.html?id='.$deal->id);
                }
            }
        });
        $deal->application?->refreshStatus();

        return $this->listSubmissions($request, $deal->fresh());
    }

    /** POST submissions/{submission}/accept — the client takes this offer: approved amount and bank go on the deal. */
    public function accept(Request $request, BankSubmission $submission)
    {
        $deal = $submission->deal;
        abort_unless(DealController::scoped($request)->whereKey($deal->id)->exists(), 404);
        abort_unless(in_array($submission->status, ['approved', 'accepted'], true), 422, 'Only an approved offer can be accepted.');
        DB::transaction(function () use ($submission, $deal, $request) {
            $deal->bankSubmissions()->where('status', 'accepted')->where('id', '!=', $submission->id)->update(['status' => 'approved', 'accepted_at' => null]);
            $submission->update(['status' => 'accepted', 'accepted_at' => now()]);
            $amount = (float) $submission->approved_amount;
            // The bank's fee (the deal value for commission) is on the registered bond amount.
            $this->deals->update($deal, ['approved_amount' => $amount, 'accepted_bank_id' => $submission->bank_id, 'sale_value' => $amount], $request->user());
            $this->deals->log($deal, $request->user(), 'Accepted the '.$submission->bank->name.' offer — R'.number_format($amount));
            $this->moveAtLeast($deal->fresh(), 'Grant accepted', $request);
        });
        $deal->application?->refreshStatus();

        return $this->listSubmissions($request, $deal->fresh());
    }

    public function destroySubmission(Request $request, BankSubmission $submission)
    {
        $deal = $submission->deal;
        abort_unless(DealController::scoped($request)->whereKey($deal->id)->exists(), 404);
        abort_if($submission->status === 'accepted', 422, 'This is the accepted offer.');
        $submission->delete();

        return $this->listSubmissions($request, $deal->fresh());
    }

    /** Moves the deal forward to the named stage when it is still before it (never backwards). */
    private function moveAtLeast(Deal $deal, string $stageName, Request $request): void
    {
        $target = PipelineStage::where('name', $stageName)->first();
        if ($target && $deal->status === 'open' && ($deal->stage?->position ?? -1) < $target->position) {
            $this->deals->update($deal, ['pipeline_stage_id' => $target->id], $request->user());
        }
    }
}
