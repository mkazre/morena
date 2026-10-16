<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Contract;
use App\Services\FileStore;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ContractController extends Controller
{
    public function index()
    {
        $all = Contract::with('staff.user')->latest('start_date')->get();
        // Only each person's latest contract counts for renewals.
        $latest = $all->groupBy('staff_id')->map(fn ($g) => $g->sortByDesc('start_date')->first()->id);

        return ['data' => $all->map(fn ($c) => $this->present($c) + ['is_current' => $latest[$c->staff_id] === $c->id])];
    }

    /** POST /contracts/{id}/renew — next term (12 months unless stated) from the day after this one ends. */
    public function renew(Request $request, Contract $contract)
    {
        $data = $request->validate(['months' => ['nullable', 'integer', 'between:1,60'], 'basic_salary' => ['nullable', 'numeric', 'min:0'],
            'taxable_allowances' => ['nullable', 'numeric', 'min:0']]);
        // Salaried staff: the renewal can carry new pay into Payroll (from the next payroll run).
        if (isset($data['basic_salary'])) {
            \App\Models\Accounting\PayrollProfile::updateOrCreate(['staff_id' => $contract->staff_id],
                ['basic_salary' => $data['basic_salary'], 'is_active' => true] + (isset($data['taxable_allowances']) ? ['taxable_allowances' => $data['taxable_allowances']] : []));
        }
        abort_if($contract->staff->status === 'terminated', 422, $contract->staff->user->name.' has left — reactivate them in the Staff Directory first.');
        $start = ($contract->expiry_date ?? now())->copy()->addDay();
        $next = Contract::create([
            'staff_id' => $contract->staff_id, 'type' => $contract->type, 'status' => 'active',
            'start_date' => $start->toDateString(), 'expiry_date' => $start->copy()->addMonths($data['months'] ?? 12)->subDay()->toDateString(),
        ]);
        if ($contract->status === 'renewal_due') {
            $contract->update(['status' => 'active']);
        }

        return $this->present($next->load('staff.user')) + ['is_current' => true];
    }

    public function store(Request $request, FileStore $files)
    {
        $data = $this->validated($request);
        $data = $this->withFile($request, $data, $files);
        $data['expiry_date'] ??= \Carbon\Carbon::parse($data['start_date'])->addMonths(12)->subDay()->toDateString(); // standard 12-month term

        return $this->present(Contract::create($data)->load('staff.user'));
    }

    public function update(Request $request, Contract $contract, FileStore $files)
    {
        $data = $this->withFile($request, $this->validated($request, partial: true), $files);
        $contract->update($data);

        return $this->present($contract->load('staff.user'));
    }

    public function download(Contract $contract, FileStore $files)
    {
        abort_unless($contract->file_path, 404, 'No signed copy uploaded for this contract yet.');

        return $files->download($contract->file_path, $contract->staff->user->name.' — '.$contract->type);
    }

    private function withFile(Request $request, array $data, FileStore $files): array
    {
        unset($data['file']);
        if ($request->hasFile('file')) {
            $data['file_path'] = $files->put($request->file('file'), 'contracts');
        }

        return $data;
    }

    private function validated(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'staff_id' => [$req, 'exists:staff,id'],
            'type' => [$req, 'string', 'max:255'],
            'start_date' => [$req, 'date'],
            'expiry_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'status' => ['sometimes', Rule::in(['active', 'renewal_due', 'probation', 'terminated'])],
            'file' => ['nullable', 'file', 'mimes:'.FileStore::ALLOWED_MIMES, 'max:'.FileStore::MAX_KB],
        ]);
    }

    private function present(Contract $c): array
    {
        return [
            'id' => $c->id,
            'staff_id' => $c->staff_id,
            'name' => $c->staff->user->name,
            'type' => $c->type,
            'start_date' => $c->start_date->toDateString(),
            'expiry_date' => $c->expiry_date?->toDateString(),
            'status' => $c->status,
            'has_file' => (bool) $c->file_path,
            'days_left' => $c->expiry_date ? (int) now()->startOfDay()->diffInDays($c->expiry_date, false) : null,
            'staff_active' => $c->staff->status !== 'terminated',
            'staff_end_date' => $c->staff->end_date?->toDateString(),
        ];
    }
}
