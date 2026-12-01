<?php

namespace App\Services\Bonds;

use App\Models\Application;
use App\Models\BankSubmission;
use App\Models\LeaveRequest;
use App\Models\PipelineStage;
use App\Models\Setting;
use App\Models\Staff;
use App\Models\User;
use App\Services\DealService;
use App\Services\Notifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Who works on which application, and whether work is on time:
 *  - assignment: manual (portal applications wait unassigned) or automatic round robin (skipping people on leave);
 *  - reassignment, with both consultants notified;
 *  - service levels (SLA): targets set in admin, and the list of what is overdue.
 */
class Workload
{
    /** Targets: hours unless the name says days. */
    public const SLA_DEFAULTS = [
        'assign_hours' => 2,            // a portal application gets a consultant
        'first_response_hours' => 4,    // the consultant first acts on it (message, document check, stage, bank)
        'doc_review_hours' => 24,       // an uploaded document is checked
        'reply_hours' => 8,             // a client's message is answered
        'bank_decision_days' => 7,      // a bank answers a submission (chase the bank after this)
        'offer_accept_days' => 5,       // an approved offer is accepted or declined by the client
    ];

    public const SLA_LABELS = [
        'assign_hours' => 'Assign a consultant to a new application', 'first_response_hours' => 'First response to a new application',
        'doc_review_hours' => 'Check an uploaded document', 'reply_hours' => 'Reply to a client message',
        'bank_decision_days' => 'Bank decision on a submission', 'offer_accept_days' => 'Approved offer accepted by the client',
    ];

    public function __construct(private Notifier $notifier, private DealService $deals) {}

    public static function targets(): array
    {
        return array_merge(self::SLA_DEFAULTS, array_intersect_key(Setting::current()->sla ?? [], self::SLA_DEFAULTS));
    }

    /** Consultants who can take new work today (active, signed-in account, not on approved leave). */
    public static function available(): Collection
    {
        $onLeave = LeaveRequest::where('status', 'approved')->whereDate('start_date', '<=', today())->whereDate('end_date', '>=', today())->pluck('staff_id');

        return Staff::query()->where('status', '!=', 'terminated')->whereNotIn('id', $onLeave)
            ->whereHas('user', fn ($u) => $u->where('status', 'active')->whereHas('roles', fn ($r) => $r->where('name', 'agent')))
            ->with('user')->orderBy('id')->get();
    }

    /** The next consultant in turn (round robin), or null when assignment is manual or nobody is available. */
    public function next(): ?Staff
    {
        $s = Setting::current();
        if ($s->assignment_mode === 'manual') {
            return null;
        }
        $pool = self::available();
        if ($pool->isEmpty()) {
            return null;
        }
        $next = $pool->first(fn ($st) => $st->id > (int) $s->assignment_last_staff_id) ?? $pool->first();
        $s->forceFill(['assignment_last_staff_id' => $next->id])->save();

        return $next;
    }

    /** Give (or move) an application to a consultant; both the new and the previous one are told. */
    public function assign(Application $app, ?Staff $to, ?User $by, string $why = ''): void
    {
        $from = $app->consultant;
        if ($from?->id === $to?->id) {
            return;
        }
        $app->forceFill(['consultant_id' => $to?->id, 'assigned_at' => $to ? now() : null])->save();
        if ($deal = $app->deal) {
            $deal->forceFill(['selling_agent_id' => $to?->id, 'branch_id' => $to?->branch_id ?? $deal->branch_id])->save();
            $deal->lead?->forceFill(['assigned_agent_id' => $to?->id])->save();
            $this->deals->log($deal, $by, $to ? 'Assigned to '.$to->user?->name.($from ? ' (was '.$from->user?->name.')' : '').($why ? ' — '.$why : '') : 'Unassigned');
            app(\App\Services\CommissionService::class)->calculateForDeal($deal->fresh());
        }
        $url = $app->deal_id ? '/sales/DealDetail.html?id='.$app->deal_id.'#application' : '/sales/Applications.html';
        if ($to?->user) {
            $this->notifier->send($to->user, 'application', $app->reference.' is now yours — '.$app->applicantLabel(), $by ? 'Assigned by '.$by->name.($why ? ': '.$why : '') : 'Assigned automatically', $url);
        }
        if ($from?->user) {
            $this->notifier->send($from->user, 'application', $app->reference.' moved to '.($to?->user?->name ?? 'nobody'), $by ? 'By '.$by->name.($why ? ': '.$why : '') : null, $url);
        }
    }

    /** The first time staff act on an application (for the first-response target). */
    public static function responded(?Application $app): void
    {
        if ($app && $app->submitted_at && ! $app->first_response_at) {
            $app->forceFill(['first_response_at' => now()])->save();
        }
    }

    // ---- service levels ------------------------------------------------------------------------------------------------

    /** Everything overdue on open applications. $staffId limits it to one consultant. */
    public function breaches(?int $staffId = null): Collection
    {
        $t = self::targets();
        $now = now();
        $apps = Application::whereNotNull('submitted_at')->whereHas('deal', fn ($d) => $d->where('status', 'open'))
            ->when($staffId, fn ($q) => $q->where('consultant_id', $staffId))
            ->with(['deal.stage', 'deal.stageHistory', 'deal.bankSubmissions.bank', 'documents', 'messages', 'consultant.user'])->get();
        $out = collect();
        $add = function (Application $a, string $kind, string $what, Carbon $due) use ($out, $now) {
            if ($due->lt($now)) {
                $out->push(['application_id' => $a->id, 'reference' => $a->reference, 'deal_id' => $a->deal_id, 'applicant' => $a->applicantLabel(),
                    'consultant_id' => $a->consultant_id, 'consultant' => $a->consultant?->user?->name, 'kind' => $kind, 'what' => $what,
                    'due_at' => $due->toIso8601String(), 'overdue_hours' => (int) round($due->diffInMinutes($now) / 60)]);
            }
        };
        foreach ($apps as $a) {
            if (! $a->consultant_id) {
                $add($a, 'assign_hours', 'No consultant yet', $a->submitted_at->copy()->addHours($t['assign_hours']));
            }
            if (! $a->first_response_at) {
                $add($a, 'first_response_hours', 'No first response yet', $a->submitted_at->copy()->addHours($t['first_response_hours']));
            }
            foreach ($a->documents->where('status', 'uploaded') as $d) {
                $add($a, 'doc_review_hours', 'Check '.$d->name, $d->updated_at->copy()->addHours($t['doc_review_hours']));
            }
            $last = $a->messages->sortBy('id')->last();
            if ($last && $last->from_client) {
                $add($a, 'reply_hours', 'Reply to the client', $last->created_at->copy()->addHours($t['reply_hours']));
            }
            foreach ($a->deal->bankSubmissions as $s) {
                if (in_array($s->status, ['submitted', 'more_info'], true) && $s->submitted_at) {
                    $add($a, 'bank_decision_days', 'Chase '.$s->bank->name.' for a decision', $s->submitted_at->copy()->addDays($t['bank_decision_days']));
                }
                if ($s->status === 'approved' && $s->decided_at && ! $a->deal->accepted_bank_id) {
                    $add($a, 'offer_accept_days', 'Get the client\'s answer on the '.$s->bank->name.' offer', $s->decided_at->copy()->addDays($t['offer_accept_days']));
                }
            }
            $stage = $a->deal->stage;
            $in = $a->deal->stageHistory->whereNull('exited_at')->sortByDesc('id')->first();
            if ($stage?->sla_days && $in) {
                $add($a, 'stage', 'Too long at "'.$stage->name.'" (target '.$stage->sla_days.' days)', Carbon::parse($in->entered_at)->addDays($stage->sla_days));
            }
        }

        return $out->sortByDesc('overdue_hours')->values();
    }

    /** Per consultant, the last 30 days: open work, overdue items, first-response speed, results. */
    public function scorecard(Collection $breaches): Collection
    {
        $t = self::targets();
        $since = now()->subDays(30);
        $recent = Application::whereNotNull('submitted_at')->where('submitted_at', '>=', $since)->get();
        $staff = Staff::whereHas('user.roles', fn ($r) => $r->where('name', 'agent'))->where('status', '!=', 'terminated')->with('user')->get();

        return $staff->map(function (Staff $s) use ($recent, $breaches, $t, $since) {
            $mine = $recent->where('consultant_id', $s->id);
            $answered = $mine->filter(fn ($a) => $a->first_response_at);
            $hours = $answered->map(fn ($a) => $a->submitted_at->diffInMinutes($a->first_response_at) / 60);
            $onTime = $answered->filter(fn ($a) => $a->submitted_at->diffInMinutes($a->first_response_at) <= $t['first_response_hours'] * 60)->count();
            $approved = BankSubmission::whereIn('status', ['approved', 'accepted'])->where('decided_at', '>=', $since)
                ->whereHas('deal', fn ($d) => $d->where('selling_agent_id', $s->id))->distinct('deal_id')->count('deal_id');

            return ['staff_id' => $s->id, 'name' => $s->user?->name,
                'open' => Application::where('consultant_id', $s->id)->whereHas('deal', fn ($d) => $d->where('status', 'open'))->count(),
                'overdue' => $breaches->where('consultant_id', $s->id)->count(), 'new_30d' => $mine->count(),
                'avg_first_response_hours' => $hours->count() ? round($hours->avg(), 1) : null,
                'on_time_percent' => $mine->count() ? (int) round(100 * $onTime / max(1, $mine->count())) : null,
                'approved_30d' => $approved,
                'registered_30d' => \App\Models\Deal::where('selling_agent_id', $s->id)->where('status', 'closed')->where('closed_at', '>=', $since)->whereNotNull('service_id')->count()];
        })->sortByDesc('overdue')->values();
    }

    /** Hourly: tell each consultant (and the admins, for unassigned work) about newly overdue items, once each. */
    public function alert(): int
    {
        $n = 0;
        foreach ($this->breaches() as $b) {
            $to = $b['consultant_id'] ? Staff::find($b['consultant_id'])?->user : $this->notifier->role(['admin', 'branch_manager']);
            if (! $to) {
                continue;
            }
            $this->notifier->send($to, 'sla', 'Overdue: '.$b['reference'].' — '.$b['what'], $b['applicant'].' · '.$b['overdue_hours'].'h past the target',
                $b['deal_id'] ? '/sales/DealDetail.html?id='.$b['deal_id'].'#application' : '/sales/Applications.html',
                'sla:'.$b['kind'].':'.$b['application_id'].':'.substr(md5($b['what'].$b['due_at']), 0, 8));
            $n++;
        }

        return $n;
    }
}
