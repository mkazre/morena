<?php

namespace App\Services\Bonds;

use App\Models\Application;
use App\Models\ApplicationDocument;
use App\Models\Deal;
use App\Models\Lead;
use App\Models\PipelineStage;
use App\Models\Setting;
use App\Models\Staff;
use App\Models\User;
use App\Services\DealService;
use App\Services\Intake;
use App\Services\Mailer;
use App\Services\Notifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Client applications: submitting one (it becomes a lead and a deal on the pipeline, with a consultant), and every
 * update the client hears about — by email and in their portal.
 */
class Applications
{
    public function __construct(private DealService $deals, private Notifier $notifier, private Mailer $mailer) {}

    /** The portal's link to one application. */
    public static function link(Application $a): string
    {
        return url('/client/#/applications/'.$a->reference);
    }

    /**
     * Submit a draft for a signed-in client: check the answers and consents, then create the lead and the deal.
     * $consents: ['popia' => true, 'declaration' => true, 'credit_check' => true when the service needs it]
     */
    public function submit(Application $app, User $client, array $consents): Application
    {
        $service = $app->service()->with(['fields', 'documents'])->firstOrFail();
        abort_unless($service->active, 422, 'This service is not taking applications at the moment.');
        $type = $client->clientProfile?->client_type ?? $app->client_type;
        abort_unless($service->allows($type), 422, 'This service is not available for your kind of account.');
        [$answers, $errors] = Intake::validate($service, $app->answers ?? [], $type);
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        $need = ['popia' => 'Please accept how we use your personal information (POPIA).', 'declaration' => 'Please confirm that your information is true and complete.'];
        if ($service->needs_credit_consent) {
            $need['credit_check'] = 'Please allow us to do a credit check — the banks need it.';
        }
        foreach ($need as $k => $msg) {
            if (empty($consents[$k])) {
                throw ValidationException::withMessages(['consents.'.$k => $msg]);
            }
        }

        return DB::transaction(function () use ($app, $client, $service, $answers, $consents, $type) {
            $app->forceFill([
                'user_id' => $client->id, 'client_type' => $type, 'answers' => $answers, 'draft_token' => null,
                'applicant_name' => $answers['client_name'] ?? $answers['full_name'] ?? $answers['entity_name'] ?? $client->name,
                'applicant_email' => $answers['client_email'] ?? $answers['email'] ?? $client->email,
                'applicant_phone' => $answers['client_phone'] ?? $answers['cell'] ?? $client->clientProfile?->phone,
                'consents' => collect($consents)->only(['popia', 'declaration', 'credit_check', 'marketing'])->map(fn ($v) => (bool) $v)->all()
                    + ['at' => now()->toIso8601String(), 'ip' => request()?->ip()],
                'submitted_at' => now(), 'status' => 'submitted',
            ])->save();
            $app->assignReference();
            $app->syncDocuments();

            // A personal link from a consultant comes back to them; otherwise round robin, or unassigned when assignment is manual.
            $invite = $app->invite_id ? \App\Models\ApplicationInvite::with('staff')->find($app->invite_id) : null;
            $consultant = $invite?->staff && $invite->staff->status !== 'terminated' ? $invite->staff : app(Workload::class)->next();
            $invite?->forceFill(['used_at' => now()])->save();
            $partner = $client->clientProfile?->type?->is_partner;
            $lead = Lead::create(['name' => $app->applicant_name, 'phone' => $app->applicant_phone, 'email' => $app->applicant_email,
                'interest_description' => $service->name.' — '.$app->reference, 'source' => 'portal',
                'assigned_agent_id' => $consultant?->id, 'status' => 'qualified']);
            $deal = $this->deals->create(array_filter([
                'lead_id' => $lead->id, 'branch_id' => $consultant?->branch_id,
                'property_title' => $answers['property_address'] ?? ($service->name.' — '.$app->applicant_name),
                'sale_value' => (float) ($answers[$this->mapped($service, 'loan_amount')] ?? 0),
                'buyer_name' => $app->applicant_name, 'selling_agent_id' => $consultant?->id, 'bond_required' => true,
                'service_id' => $service->id, 'client_user_id' => $partner ? null : $client->id, 'referrer_user_id' => $partner ? $client->id : null,
            ], fn ($v) => $v !== null) + $this->dealFields($service, $answers), $client);
            $app->forceFill(['deal_id' => $deal->id, 'consultant_id' => $consultant?->id, 'assigned_at' => $consultant ? now() : null])->save();
            $this->deals->log($deal, $client, 'Application '.$app->reference.' received from the client portal ('.$service->name.')');

            $this->notifyStaff($app, $consultant, ($consultant ? 'New application ' : 'Unassigned application ').$app->reference.' — '.$service->name,
                $app->applicantLabel().' applied in the client portal.'.($consultant ? '' : ' Assign a consultant in Client Applications.'));
            $this->toClient($app, 'We have your application ('.$app->reference.')',
                "Thank you — we have your {$service->name} application.\n\nYour reference is {$app->reference}. "
                .($consultant ? "Your consultant is {$consultant->user?->name}" : 'A consultant will be assigned to you shortly')
                .', and will be in touch'.($this->setting('office_hours') ? ' during office hours ('.$this->setting('office_hours').')' : '').".\n\n"
                .$this->outstandingText($app), 'Track my application');

            return $app->fresh(['documents.files', 'deal.stage', 'service', 'consultant.user']);
        });
    }

    /** Answers that are copied onto the deal (loan amount, purchase price, address, ERF, ID number). */
    private function dealFields($service, array $answers): array
    {
        $out = [];
        foreach ($service->fields as $f) {
            if ($f->maps_to && isset($answers[$f->key]) && in_array($f->maps_to, ['loan_amount', 'purchase_price', 'deposit_amount', 'property_address', 'erf_number', 'applicant_id_number'], true)) {
                $out[$f->maps_to] = $answers[$f->key];
            }
        }

        return $out;
    }

    private function mapped($service, string $target): string
    {
        return $service->fields->firstWhere('maps_to', $target)?->key ?? $target;
    }

    /** The client's choice if valid; otherwise the active consultant with the fewest open applications. */
    public function pickConsultant(?int $chosen): ?Staff
    {
        $pool = Staff::query()->where('status', '!=', 'terminated')->whereHas('user', fn ($u) => $u->where('status', 'active')->whereHas('roles', fn ($r) => $r->where('name', 'agent')));
        if ($chosen && ($s = (clone $pool)->find($chosen))) {
            return $s;
        }

        return $pool->withCount(['sellingDeals as open_count' => fn ($q) => $q->where('status', 'open')])->orderBy('open_count')->orderBy('id')->first();
    }

    // ---- what the client hears ----------------------------------------------------------------------------------

    /** Called when a deal moves stage: the client's tracker updates, and the client gets an email if the stage says so. */
    public function stageChanged(Deal $deal, bool $moved = true): void
    {
        $app = $deal->application;
        if (! $app) {
            return;
        }
        $app->refreshStatus();
        if ($moved) {
            Workload::responded($app);
        }
        if (! $moved || $deal->status === 'lost') {
            return; // a decline or withdrawal is explained by the consultant personally
        }
        $stage = $deal->stage;
        if (! $stage || ! $stage->client_visible || ! $stage->notify_client) {
            return;
        }
        $label = $stage->client_label ?: $stage->name;
        $this->toClient($app, 'Update on '.$app->reference.': '.$label, trim(($stage->client_description ?: 'Your application has moved on to the next step.')."\n\n".$this->outstandingText($app)), 'See my progress');
    }

    public function documentReviewed(ApplicationDocument $doc): void
    {
        $app = $doc->application;
        if ($doc->status === 'rejected') {
            $this->toClient($app, 'Please upload again: '.$doc->name, "We could not use the {$doc->name} you sent".($doc->review_note ? ": {$doc->review_note}" : '.')."\n\nPlease upload a new copy in your portal.", 'Upload it now');
        }
    }

    public function documentRequested(ApplicationDocument $doc): void
    {
        $this->toClient($doc->application, 'Document needed: '.$doc->name, 'Your consultant needs one more document for '.$doc->application->reference.": {$doc->name}."
            .($doc->description ? "\n\n{$doc->description}" : '').($doc->due_on ? "\n\nPlease upload it by ".$doc->due_on->format('j F Y').'.' : ''), 'Upload it now');
    }

    public function consultantMessage(Application $app, string $text, User $from): void
    {
        $this->toClient($app, 'Message from '.$from->name.' about '.$app->reference, $text, 'Reply in your portal');
    }

    public function offerReceived(Application $app, string $bank): void
    {
        $this->toClient($app, 'Good news: an offer from '.$bank, "{$bank} has approved your application {$app->reference}. Your consultant will take you through the offer — you can see it in your portal.", 'See the offer');
    }

    /** Client uploaded or wrote something: tell their consultant (or the admins when no consultant yet). */
    public function notifyStaff(Application $app, ?Staff $consultant, string $title, ?string $body = null): void
    {
        $to = $consultant?->user ? collect([$consultant->user]) : $this->notifier->role(['admin']);
        $url = $app->deal_id ? '/sales/DealDetail.html?id='.$app->deal_id.'#application' : '/sales/Applications.html';
        $this->notifier->send($to, 'application', $title, $body, $url);
    }

    /** Email to the client (the account holder; and the buyer, when a partner applied for them). */
    public function toClient(Application $app, string $subject, string $body, string $button): void
    {
        $app->loadMissing('user.clientProfile');
        $send = collect();
        if ($app->user && ($app->user->clientProfile?->email_updates ?? true)) {
            $send->push([$app->user->email, $app->user->name]);
        }
        $buyer = $app->answers['client_email'] ?? null;
        if ($buyer && filter_var($buyer, FILTER_VALIDATE_EMAIL) && strcasecmp($buyer, (string) $app->user?->email) !== 0) {
            $send->push([$buyer, $app->answers['client_name'] ?? '']);
        }
        foreach ($send->unique(0) as [$email, $name]) {
            $first = trim(strtok((string) $name, ' ') ?: '');
            $isHolder = strcasecmp($email, (string) $app->user?->email) === 0;
            $this->mailer->send($email, $subject, ($first ? "Dear {$first},\n\n" : '').$body, $app, null, $app->consultant?->user?->email,
                $isHolder ? ['heading' => $subject, 'actionUrl' => self::link($app), 'actionText' => $button] : ['heading' => $subject]);
        }
    }

    private function outstandingText(Application $app): string
    {
        $open = $app->documents()->whereIn('status', ['outstanding', 'rejected'])->pluck('name');
        if ($open->isEmpty()) {
            return '';
        }

        return "Documents we still need:\n- ".$open->implode("\n- ")."\n\nYou can upload them in your portal at any time.";
    }

    private function setting(string $k): ?string
    {
        return Setting::current()->getAttribute($k);
    }
}
