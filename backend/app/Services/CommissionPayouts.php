<?php

namespace App\Services;

use App\Models\Accounting\PayrollTaxTable;
use App\Models\Commission;
use App\Models\CommissionPayslip;
use App\Models\Staff;
use App\Models\User;
use App\Services\Accounting\Automation;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Paying out commission. A deal's commission can be paid in parts (an advance, then the balance on
 * registration) on any date. Every payment to every agent becomes a commission payslip with tax:
 *
 *  - "table": the SARS tax table, cumulative over the tax year. The agent's commission so far this tax year
 *    (including this payment) is annualised over the months elapsed, taxed by the table less rebates, and the
 *    tax due to date minus the tax already deducted this year is deducted now. Uneven payments come out fair.
 *  - "fixed": a fixed percentage, e.g. from a SARS tax directive.
 */
class CommissionPayouts
{
    public function __construct(private Automation $accounting) {}

    /** Who is paid on this commission: [role, staff, share, paid, outstanding]. */
    public function recipients(Commission $c): Collection
    {
        $paid = $c->payslips()->selectRaw('role, staff_id, sum(gross) as total')->groupBy('role', 'staff_id')->get()
            ->mapWithKeys(fn ($r) => [$r->role.'|'.$r->staff_id => (float) $r->total]);

        return collect([['agent', $c->agent_id, $c->agent_share], ['co_agent', $c->co_agent_id, $c->co_agent_share], ['referral', $c->referral_agent_id, $c->referral_fee_amount]])
            ->filter(fn ($r) => $r[1] && $r[2] > 0)
            ->map(function ($r) use ($paid) {
                $done = $paid[$r[0].'|'.$r[1]] ?? 0.0;

                return ['role' => $r[0], 'staff_id' => $r[1], 'staff' => Staff::with('user')->find($r[1]), 'share' => round($r[2], 2),
                    'paid' => round($done, 2), 'outstanding' => round(max($r[2] - $done, 0), 2)];
            })->values();
    }

    /** Tax on a payment of $gross to $staff on $paidOn (excluding $ignore, when recalculating a preview). */
    public function tax(Staff $staff, float $gross, string $paidOn): array
    {
        if ($staff->commission_tax_method === 'fixed') {
            $pct = (float) ($staff->commission_tax_percent ?? 0);

            return ['method' => 'fixed', 'percent' => $pct, 'tax' => round($gross * $pct / 100, 2), 'tax_year' => PayrollTaxTable::forDate($paidOn)?->label,
                'workings' => ['basis' => 'Fixed rate of '.$pct.'% (tax directive)']];
        }

        $t = PayrollTaxTable::forDate($paidOn);
        if (! $t) {
            throw ValidationException::withMessages(['paid_on' => 'No SARS tax table covers '.Carbon::parse($paidOn)->format('j M Y')
                .'. Add it under Finance → Payroll → Tax tables, or set this agent to a fixed tax %.']);
        }
        $start = Carbon::parse($t->starts_on)->startOfMonth();
        $months = (int) min(max((int) round($start->diffInMonths(Carbon::parse($paidOn)->startOfMonth())) + 1, 1), 12);
        $prior = CommissionPayslip::where('staff_id', $staff->id)->whereBetween('paid_on', [$t->starts_on->toDateString(), $t->ends_on->toDateString()]);
        $priorGross = (float) (clone $prior)->sum('gross');
        $priorTax = (float) (clone $prior)->sum('tax');
        $ytd = $priorGross + $gross;
        $annualised = round($ytd * 12 / $months, 2);
        $dob = $staff->birthday();
        $age = $dob ? (int) floor($dob->diffInYears($t->ends_on)) : 0;
        $rebates = $t->rebate_primary + ($age >= 65 ? $t->rebate_secondary : 0) + ($age >= 75 ? $t->rebate_tertiary : 0);
        $annualTax = max($t->annualTax($annualised) - $rebates, 0);
        $dueToDate = round($annualTax * $months / 12, 2);
        $tax = round(min(max($dueToDate - $priorTax, 0), $gross), 2);

        return ['method' => 'table', 'percent' => null, 'tax' => $tax, 'tax_year' => $t->label, 'workings' => [
            'basis' => 'SARS tax table '.$t->label.', cumulative', 'months_into_tax_year' => $months,
            'commission_before_this_payment' => round($priorGross, 2), 'commission_this_tax_year' => round($ytd, 2),
            'annualised_income' => $annualised, 'rebates' => round($rebates, 2), 'age' => (int) $age,
            'annual_tax_after_rebates' => round($annualTax, 2), 'tax_due_to_date' => $dueToDate, 'tax_already_deducted' => round($priorTax, 2),
        ]];
    }

    /**
     * Pay commission. $amounts = ['agent|12' => 25000, ...] (omit to pay everyone's outstanding share).
     *
     * @return Collection<int, CommissionPayslip>
     */
    public function pay(Commission $c, string $kind, string $paidOn, ?array $amounts, ?string $notes, ?User $by): Collection
    {
        $c->loadMissing('deal');
        abort_if($c->deal->status === 'lost', 422, 'This deal was lost — there is no commission to pay.');
        $recipients = $this->recipients($c);
        $lines = $recipients->map(function ($r) use ($amounts) {
            $key = $r['role'].'|'.$r['staff_id'];
            $amount = $amounts === null ? $r['outstanding'] : round((float) ($amounts[$key] ?? 0), 2);
            if ($amount > $r['outstanding'] + 0.01) {
                throw ValidationException::withMessages(['amounts' => 'You can pay '.$r['staff']->user->name.' at most R '.number_format($r['outstanding'], 2).' on this deal.']);
            }

            return $r + ['amount' => $amount];
        })->filter(fn ($r) => $r['amount'] > 0);
        if ($lines->isEmpty()) {
            throw ValidationException::withMessages(['amounts' => 'Nothing to pay — enter an amount for at least one agent.']);
        }

        return DB::transaction(function () use ($c, $kind, $paidOn, $notes, $by, $lines) {
            $slips = $lines->map(function ($r) use ($c, $kind, $paidOn, $notes, $by) {
                $tax = $this->tax($r['staff'], $r['amount'], $paidOn);
                $slip = CommissionPayslip::create([
                    'commission_id' => $c->id, 'deal_id' => $c->deal_id, 'staff_id' => $r['staff_id'], 'role' => $r['role'], 'kind' => $kind,
                    'paid_on' => $paidOn, 'tax_year' => $tax['tax_year'], 'gross' => $r['amount'], 'tax_method' => $tax['method'],
                    'tax_percent' => $tax['percent'], 'tax' => $tax['tax'], 'net' => round($r['amount'] - $tax['tax'], 2),
                    'workings' => $tax['workings'], 'notes' => $notes, 'created_by' => $by?->id,
                ]);
                $entry = $this->accounting->postCommissionPayslip($slip->load('deal'), $by);
                if ($entry) {
                    $slip->updateQuietly(['journal_entry_id' => $entry->id]);
                }

                return $slip;
            });

            $fullyPaid = $this->recipients($c)->every(fn ($r) => $r['outstanding'] <= 0.01);
            $c->update($fullyPaid ? ['status' => 'paid', 'paid_at' => Carbon::parse($paidOn)->setTimeFrom(now())] : ['status' => 'pending']);

            foreach ($slips as $s) {
                app(Notifier::class)->send(Staff::find($s->staff_id)->user_id, 'commission_paid',
                    'Commission paid: R '.number_format($s->net, 2).' after tax', $c->deal->property_title.' · '.CommissionPayslip::KINDS[$s->kind],
                    '/work/Payslip.html?type=commission&id='.$s->id, 'commission-payslip-'.$s->id);
            }

            return $slips;
        });
    }
}
