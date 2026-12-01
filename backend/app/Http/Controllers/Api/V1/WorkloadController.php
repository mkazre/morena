<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\ApplicationInvite;
use App\Models\PipelineStage;
use App\Models\Service;
use App\Models\Setting;
use App\Models\Staff;
use App\Services\Bonds\Workload;
use App\Services\Mailer;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Assigning applications, consultants' personal application links, and service levels (SLA). */
class WorkloadController extends Controller
{
    public function __construct(private Workload $work) {}

    /** POST applications/{application}/assign {staff_id|null, reason} — admins and managers. */
    public function assign(Request $request, Application $application)
    {
        $data = $request->validate(['staff_id' => ['nullable', Rule::exists('staff', 'id')], 'reason' => ['nullable', 'string', 'max:200']]);
        $to = isset($data['staff_id']) ? Staff::with('user')->find($data['staff_id']) : null;
        abort_if($to && $to->status === 'terminated', 422, 'That consultant has left.');
        $this->work->assign($application->load(['consultant.user', 'deal.lead']), $to, $request->user(), $data['reason'] ?? '');

        return ['ok' => true, 'consultant' => $to?->user?->name];
    }

    /** GET workload/consultants — who applications can be given to (with their open count and whether they are on leave). */
    public function consultants()
    {
        $available = Workload::available()->pluck('id');

        return ['data' => Staff::where('status', '!=', 'terminated')->whereHas('user.roles', fn ($r) => $r->where('name', 'agent'))->with('user')->get()
            ->map(fn ($s) => ['id' => $s->id, 'name' => $s->user?->name, 'available' => $available->contains($s->id),
                'open' => Application::where('consultant_id', $s->id)->whereHas('deal', fn ($d) => $d->where('status', 'open'))->count()])
            ->sortBy('name')->values()];
    }

    // ---- personal application links -------------------------------------------------------------------------------

    /** POST invites {service_id, client_name, client_email, client_phone, note, send} — a link that opens one service for one client. */
    public function invite(Request $request, Mailer $mailer)
    {
        $data = $request->validate([
            'service_id' => ['required', Rule::exists('services', 'id')->where('active', true)], 'client_name' => ['nullable', 'string', 'max:160'],
            'client_email' => ['nullable', 'email', 'max:160', 'required_if:send,true'], 'client_phone' => ['nullable', 'string', 'max:30'],
            'note' => ['nullable', 'string', 'max:1000'], 'send' => ['sometimes', 'boolean'], 'staff_id' => ['nullable', Rule::exists('staff', 'id')],
        ], ['client_email.required_if' => 'Enter the client\'s email to send the link, or untick "Email it".']);
        $me = $request->user();
        // Admins and managers may create a link on a consultant's behalf; everyone else creates their own.
        $staffId = $me->hasAnyRole(['admin', 'branch_manager']) && ! empty($data['staff_id']) ? $data['staff_id'] : $me->staff?->id;
        abort_unless($staffId, 422, 'You need a staff profile (Staff Directory) to send application links.');
        $inv = ApplicationInvite::create(collect($data)->only(['service_id', 'client_name', 'client_email', 'client_phone', 'note'])->all()
            + ['token' => Str::random(40), 'staff_id' => $staffId, 'created_by' => $me->id, 'expires_at' => now()->addDays(60)]);
        $inv->load(['service', 'staff.user']);
        if ($request->boolean('send') && $inv->client_email) {
            $s = Setting::current();
            $first = trim(strtok((string) $inv->client_name, ' ') ?: '');
            $who = $inv->staff->user;
            $mailer->send($inv->client_email, 'Your '.$inv->service->name.' application with '.$s->company_name,
                ($first ? "Dear {$first},\n\n" : '')."Thank you for speaking with me. As promised, here is your personal link to start your {$inv->service->name} application. "
                ."It takes about ten minutes, you can upload your documents from your phone, and you can follow every step afterwards in your client portal.\n\n"
                .($inv->note ? $inv->note."\n\n" : '')."Any questions, call me on ".($who->phone ?: $s->company_phone).".\n\nKind regards,\n{$who->name}\n{$s->company_name}",
                $inv, $me, $who->email, ['heading' => 'Start your '.$inv->service->name, 'actionUrl' => $inv->url(), 'actionText' => 'Start my application',
                    'note' => 'This link is personal to you and stays valid for 60 days.']);
            $inv->forceFill(['emailed_at' => now()])->save();
        }

        return $this->inviteRow($inv);
    }

    private function inviteRow(ApplicationInvite $i): array
    {
        $app = Application::where('invite_id', $i->id)->latest('id')->first();

        return ['id' => $i->id, 'url' => $i->url(), 'service' => $i->service->name, 'consultant' => $i->staff?->user?->name, 'client_name' => $i->client_name,
            'client_email' => $i->client_email, 'client_phone' => $i->client_phone, 'opened' => $i->opened, 'emailed_at' => $i->emailed_at?->toIso8601String(),
            'used_at' => $i->used_at?->toIso8601String(), 'created_at' => $i->created_at?->toIso8601String(), 'expired' => ! $i->usable(),
            'application' => $app?->reference, 'deal_id' => $app?->deal_id];
    }

    /** GET invites — my links (admins and managers: everyone's). */
    public function invites(Request $request)
    {
        $me = $request->user();
        $q = ApplicationInvite::with(['service', 'staff.user'])->latest('id')->limit(200)
            ->when(! $me->hasAnyRole(['admin', 'branch_manager']), fn ($q) => $q->where('staff_id', $me->staff?->id ?? 0));

        return ['data' => $q->get()->map(fn ($i) => $this->inviteRow($i)), 'services' => Service::ordered()->where('active', true)->get(['id', 'name'])];
    }

    // ---- service levels ---------------------------------------------------------------------------------------------

    /** GET sla — targets, what is overdue, and the consultants' scorecard (consultants see their own). */
    public function sla(Request $request)
    {
        $me = $request->user();
        $own = ! $me->hasAnyRole(['admin', 'branch_manager']);
        $breaches = $this->work->breaches($own ? ($me->staff?->id ?? 0) : null);
        $card = $this->work->scorecard($own ? $breaches : $this->work->breaches());

        return ['targets' => Workload::targets(), 'labels' => Workload::SLA_LABELS, 'assignment_mode' => Setting::current()->assignment_mode,
            'stages' => PipelineStage::ordered()->get(['id', 'name', 'sla_days']), 'breaches' => $breaches,
            'scorecard' => $own ? $card->where('staff_id', $me->staff?->id)->values() : $card,
            'totals' => ['overdue' => $breaches->count(), 'by_kind' => $breaches->countBy('kind'),
                'unassigned' => Application::whereNotNull('submitted_at')->whereNull('consultant_id')->whereHas('deal', fn ($d) => $d->where('status', 'open'))->count()]];
    }

    /** PUT sla — admins: targets, stage limits and how new portal applications are assigned. */
    public function saveSla(Request $request)
    {
        $rules = ['assignment_mode' => ['sometimes', Rule::in(['auto', 'manual'])], 'stages' => ['sometimes', 'array'], 'stages.*' => ['nullable', 'integer', 'between:1,365']];
        foreach (array_keys(Workload::SLA_DEFAULTS) as $k) {
            $rules['targets.'.$k] = ['sometimes', 'integer', 'between:1,720'];
        }
        $data = $request->validate($rules);
        $s = Setting::current();
        if (isset($data['targets'])) {
            $s->sla = array_merge(Workload::targets(), $data['targets']);
        }
        if (isset($data['assignment_mode'])) {
            $s->assignment_mode = $data['assignment_mode'];
        }
        $s->save();
        foreach ($data['stages'] ?? [] as $id => $days) {
            PipelineStage::whereKey($id)->update(['sla_days' => $days ?: null]);
        }

        return $this->sla($request);
    }
}
