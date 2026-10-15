<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Accounting\PayrollProfile;
use App\Models\Accounting\Payslip;
use App\Models\CommissionPayslip;
use App\Models\Setting;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Salary payslips (monthly payroll) and commission payslips (each commission payment) in one place.
 * Staff see only their own; admin, finance and HR see everyone's.
 */
class PayslipController extends Controller
{
    private static function seesAll(User $user): bool
    {
        return $user->hasAnyRole(['admin', 'finance', 'hr']);
    }

    public static function commissionRow(CommissionPayslip $p): array
    {
        return [
            'id' => $p->id, 'type' => 'commission', 'number' => $p->number, 'name' => $p->staff?->user?->name, 'staff_id' => $p->staff_id,
            'deal_id' => $p->deal_id, 'property' => $p->deal?->property_title, 'role' => $p->role, 'role_label' => CommissionPayslip::ROLES[$p->role],
            'kind' => $p->kind, 'kind_label' => CommissionPayslip::KINDS[$p->kind], 'paid_on' => $p->paid_on->toDateString(), 'tax_year' => $p->tax_year,
            'gross' => $p->gross, 'tax' => $p->tax, 'other_deductions' => $p->other_deductions, 'net' => $p->net,
        ];
    }

    /** GET /my-payslips?staff_id= — salary + commission payslips, newest first, with tax-year totals. */
    public function mine(Request $request)
    {
        $user = $request->user();
        $staff = $request->filled('staff_id') && self::seesAll($user) ? Staff::findOrFail($request->integer('staff_id')) : $user->staff;
        if (! $staff) {
            return ['data' => [], 'totals' => null];
        }
        $commission = CommissionPayslip::with('deal', 'staff.user')->where('staff_id', $staff->id)->get()->map(fn ($p) => self::commissionRow($p));
        $salary = Payslip::with('run')->where('staff_id', $staff->id)->whereHas('run', fn ($r) => $r->where('status', 'finalised'))->get()
            ->map(fn ($p) => ['id' => $p->id, 'type' => 'salary', 'number' => 'Salary '.$p->run->period, 'property' => null,
                'kind' => 'salary', 'kind_label' => 'Salary — '.\Carbon\Carbon::parse($p->run->period.'-01')->format('F Y'),
                'paid_on' => $p->run->pay_date->toDateString(), 'tax_year' => null, 'gross' => $p->gross, 'tax' => $p->paye,
                'other_deductions' => round($p->uif_employee + $p->retirement + $p->other_deductions, 2), 'net' => $p->net]);
        $rows = $commission->concat($salary)->sortByDesc('paid_on')->values();
        $thisYear = $rows->filter(fn ($r) => substr($r['paid_on'], 0, 4) === now()->format('Y'));

        return [
            'staff' => ['id' => $staff->id, 'name' => $staff->user->name, 'tax_method' => $staff->commission_tax_method, 'tax_percent' => $staff->commission_tax_percent,
                'tax_number' => $staff->tax_number, 'id_number' => $staff->id_number, 'bank_name' => $staff->bank_name, 'bank_branch_code' => $staff->bank_branch_code,
                'bank_account' => $staff->bank_account_number ? '••••'.substr($staff->bank_account_number, -4) : null],
            'data' => $rows,
            'totals' => ['gross' => round($thisYear->sum('gross'), 2), 'tax' => round($thisYear->sum('tax'), 2), 'net' => round($thisYear->sum('net'), 2),
                'commission_net' => round($thisYear->where('type', 'commission')->sum('net'), 2), 'year' => now()->format('Y')],
        ];
    }

    /** GET /payslips/{salary|commission}/{id} — printable payslip. */
    public function show(Request $request, string $type, int $id)
    {
        $user = $request->user();
        $company = Setting::current()->only(['company_name', 'vat_number']);
        if ($type === 'salary') {
            $p = Payslip::with(['staff.user', 'staff.branch', 'run'])->findOrFail($id);
            abort_unless(self::seesAll($user) || ($p->staff_id === $user->staff?->id && $p->run->status === 'finalised'), 404);

            return ['type' => 'salary', 'company' => $company, 'employee' => $this->employee($p->staff),
                'period' => $p->run->period, 'pay_date' => $p->run->pay_date->toDateString(), 'status' => $p->run->status]
                + $p->only(['id', 'basic_salary', 'allowances', 'gross', 'retirement', 'paye', 'uif_employee', 'uif_employer', 'sdl', 'other_deductions', 'net', 'workings']);
        }
        $p = CommissionPayslip::with(['staff.user', 'staff.branch', 'deal', 'commission'])->findOrFail($id);
        abort_unless(self::seesAll($user) || $p->staff_id === $user->staff?->id, 404);
        $c = $p->commission;

        return self::commissionRow($p) + ['type' => 'commission', 'company' => $company, 'employee' => $this->employee($p->staff),
            'tax_method' => $p->tax_method, 'tax_percent' => $p->tax_percent, 'workings' => $p->workings, 'notes' => $p->notes,
            'deal' => ['property' => $p->deal->property_title, 'sale_value' => (float) $p->deal->sale_value, 'rate_percent' => $p->deal->rate(),
                'commission_amount' => $c->commission_amount, 'share' => $c->shareFor($p->staff_id),
                'paid_before' => round((float) CommissionPayslip::where('commission_id', $c->id)->where('staff_id', $p->staff_id)->where('id', '<', $p->id)->sum('gross'), 2)],
        ];
    }

    /** GET /commission-payslips?staff_id=&from=&to= — every commission payment (finance). */
    public function commissionIndex(Request $request)
    {
        $q = CommissionPayslip::with('staff.user', 'deal')
            ->when($request->filled('staff_id'), fn ($q) => $q->where('staff_id', $request->integer('staff_id')))
            ->when($request->filled('from'), fn ($q) => $q->where('paid_on', '>=', $request->date('from')->toDateString()))
            ->when($request->filled('to'), fn ($q) => $q->where('paid_on', '<=', $request->date('to')->toDateString()))
            ->latest('paid_on')->latest('id');
        $rows = $q->limit(1000)->get();

        return ['data' => $rows->map(fn ($p) => self::commissionRow($p)),
            'totals' => ['gross' => round($rows->sum('gross'), 2), 'tax' => round($rows->sum('tax'), 2), 'net' => round($rows->sum('net'), 2)]];
    }

    /** PUT /staff/{id}/commission-tax {commission_tax_method, commission_tax_percent, tax_number, bank details} */
    public function saveTaxSettings(Request $request, Staff $staff)
    {
        $data = $request->validate([
            'commission_tax_method' => ['required', Rule::in(['table', 'fixed'])],
            'commission_tax_percent' => ['nullable', 'required_if:commission_tax_method,fixed', 'numeric', 'between:0,60'],
            'tax_number' => ['nullable', 'string', 'max:20'], 'id_number' => ['nullable', 'string', 'max:20'],
            'bank_name' => ['nullable', 'string', 'max:60'], 'bank_account_number' => ['nullable', 'string', 'max:30'], 'bank_branch_code' => ['nullable', 'string', 'max:10'],
        ]);
        if ($data['commission_tax_method'] === 'table') {
            $data['commission_tax_percent'] = null;
        }
        if (array_key_exists('bank_account_number', $data) && ($data['bank_account_number'] === null || str_contains((string) $data['bank_account_number'], '•'))) {
            unset($data['bank_account_number']); // blank or masked = keep what's on file
        }
        $staff->update($data);

        return ['ok' => true];
    }

    private function employee(Staff $s): array
    {
        $profile = PayrollProfile::where('staff_id', $s->id)->first();
        $account = $s->bank_account_number ?: $profile?->bank_account_number;

        return ['name' => $s->user->name, 'role' => $s->role_title, 'branch' => $s->branch?->name,
            'employment' => $s->employment_type === 'independent_contractor' ? 'Independent contractor' : 'Employee',
            'tax_number' => $s->tax_number ?: $profile?->tax_number, 'id_number' => $s->id_number ?: $profile?->id_number,
            'bank' => $s->bank_name ?: $profile?->bank_name, 'account' => $account ? '••••'.substr($account, -4) : null];
    }
}
