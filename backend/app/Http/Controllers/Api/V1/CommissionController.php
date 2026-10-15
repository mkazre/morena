<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\CommissionResource;
use App\Models\Commission;
use App\Models\CommissionPayslip;
use App\Services\CommissionPayouts;
use App\Support\Scope;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CommissionController extends Controller
{
    /** GET /commissions?month=2026-10&agent_id= — ledger plus summary totals. */
    public function index(Request $request)
    {
        $user = $request->user();
        $byAgent = fn ($q, $id) => $q->involvingAgent($id);
        $byBranch = fn ($q, $branchId) => $q->whereHas('deal', fn ($d) => $d->where('branch_id', $branchId));
        $q = Scope::filters($user->hasRole('finance') ? Commission::query() : Scope::apply(Commission::query(), $user, $byAgent, $byBranch), $request, $user, $byAgent, $byBranch)
            ->with(['deal.stage', 'agent.user', 'coAgent.user', 'tier', 'payslips']);

        if ($request->filled('month')) {
            [$y, $m] = explode('-', $request->string('month'));
            $q->where(fn ($w) => $w->where('status', 'pending')
                ->orWhere(fn ($p) => $p->whereYear('paid_at', $y)->whereMonth('paid_at', $m)));
        }

        $rows = $q->orderByRaw("status = 'paid'")->latest('paid_at')->latest('id')->get();
        $staffId = Scope::isOrgWide($user) || $user->hasRole('finance') ? null : $user->staff?->id;
        $ytd = $rows->filter(fn ($c) => $c->status === 'paid' && $c->paid_at?->year === now()->year);
        $thisMonth = $rows->filter(fn ($c) => $c->status === 'paid' && $c->paid_at?->isSameMonth(now()));
        $pending = $rows->where('status', 'pending');
        $share = fn ($c) => $staffId ? $c->shareFor($staffId) : $c->grossAmount();

        if ($staffId) {
            // An agent's own figures come from their payslips, so advances count as soon as they're paid.
            $slips = CommissionPayslip::where('staff_id', $staffId);
            $paidMonth = (float) (clone $slips)->whereBetween('paid_on', [now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString()])->sum('gross');
            $owed = $pending->sum(fn ($c) => max($c->shareFor($staffId) - $c->payslips->where('staff_id', $staffId)->sum('gross'), 0));

            return [
                'data' => CommissionResource::collection($rows),
                'summary' => [
                    'paid_this_month' => round($paidMonth, 2), 'pending' => round($owed, 2), 'payable_this_month' => round($paidMonth + $owed, 2),
                    'agency_share' => 0, 'paid_ytd' => round((float) (clone $slips)->whereYear('paid_on', now()->year)->sum('gross'), 2),
                ],
            ];
        }

        return [
            'data' => CommissionResource::collection($rows),
            'summary' => [
                'paid_this_month' => round($thisMonth->sum($share), 2),
                'pending' => round($pending->sum($share), 2),
                'payable_this_month' => round($thisMonth->sum($share) + $pending->sum($share), 2),
                'agency_share' => round($thisMonth->sum('agency_share') + $pending->sum('agency_share'), 2),
                'paid_ytd' => round($ytd->sum($share), 2),
            ],
        ];
    }

    /** Pay everyone's outstanding share today, in full (the one-click option). */
    public function markPaid(Request $request, Commission $commission, CommissionPayouts $payouts)
    {
        abort_if($commission->status === 'paid', 422, 'Already paid.');
        $payouts->pay($commission, $commission->payslips()->exists() ? 'balance' : 'full', now()->toDateString(), null, null, $request->user());

        return new CommissionResource($commission->fresh(['deal', 'agent.user', 'coAgent.user', 'tier']));
    }

    /** GET /commissions/{id}/payout?paid_on= — who is owed what, with a tax preview on the outstanding amounts. */
    public function payout(Request $request, Commission $commission, CommissionPayouts $payouts)
    {
        $paidOn = $request->date('paid_on')?->toDateString() ?? now()->toDateString();

        return [
            'deal' => ['id' => $commission->deal_id, 'property' => $commission->deal->property_title, 'stage' => $commission->deal->stage?->name, 'status' => $commission->deal->status],
            'commission_amount' => $commission->commission_amount, 'status' => $commission->status,
            'warning' => ! \App\Models\Accounting\PayrollTaxTable::forDate($paidOn) && $payouts->recipients($commission)->contains(fn ($r) => $r['staff']->commission_tax_method === 'table')
                ? 'There is no SARS tax table for '.\Carbon\Carbon::parse($paidOn)->format('j M Y').' yet. Add the current tax year under Finance → Payroll → Tax tables (or set the agent to a fixed tax %) before paying.' : null,
            'recipients' => $payouts->recipients($commission)->map(function ($r) use ($payouts, $paidOn) {
                $preview = $r['outstanding'] > 0 ? rescue(fn () => $payouts->tax($r['staff'], $r['outstanding'], $paidOn), null, false) : null;

                return ['key' => $r['role'].'|'.$r['staff_id'], 'role' => $r['role'], 'role_label' => CommissionPayslip::ROLES[$r['role']],
                    'staff_id' => $r['staff_id'], 'name' => $r['staff']->user->name, 'share' => $r['share'], 'paid' => $r['paid'], 'outstanding' => $r['outstanding'],
                    'tax_method' => $r['staff']->commission_tax_method, 'tax_percent' => $r['staff']->commission_tax_percent,
                    'preview_tax' => $preview['tax'] ?? null, 'preview_net' => $preview ? round($r['outstanding'] - $preview['tax'], 2) : null];
            }),
            'payslips' => $commission->payslips()->with('staff.user')->orderBy('paid_on')->get()->map(fn ($p) => PayslipController::commissionRow($p)),
        ];
    }

    /** POST /commissions/{id}/pay {kind, paid_on, amounts: {"agent|12": 25000}, notes} */
    public function pay(Request $request, Commission $commission, CommissionPayouts $payouts)
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(CommissionPayslip::KINDS))],
            'paid_on' => ['required', 'date', 'before_or_equal:'.now()->addDays(7)->toDateString()],
            'amounts' => ['required', 'array'], 'amounts.*' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);
        $slips = $payouts->pay($commission, $data['kind'], $data['paid_on'], $data['amounts'], $data['notes'] ?? null, $request->user());

        return ['payslips' => $slips->map(fn ($p) => PayslipController::commissionRow($p->load('staff.user', 'deal'))), 'status' => $commission->fresh()->status];
    }
}
