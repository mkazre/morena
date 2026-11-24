<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Models\Accounting\Account;
use App\Models\Accounting\Payment;
use App\Services\Accounting\PaymentService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PaymentController extends Controller
{
    public function index(Request $request)
    {
        $q = Payment::with(['contact', 'bankAccount'])
            ->when($request->filled('direction'), fn ($q) => $q->where('direction', $request->string('direction')))
            ->when($request->filled('from'), fn ($q) => $q->where('date', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($q) => $q->where('date', '<=', $request->date('to')))
            ->orderByDesc('date')->orderByDesc('id')->limit(500);

        return ['data' => $q->get()->map(fn ($p) => [
            'id' => $p->id, 'number' => $p->number, 'direction' => $p->direction, 'date' => $p->date->toDateString(),
            'contact' => $p->contact?->name, 'bank_account' => $p->bankAccount->name, 'amount' => $p->amount,
            'method' => $p->method, 'reference' => $p->reference, 'status' => $p->status, 'journal_entry_id' => $p->journal_entry_id,
            'receipt_url' => $p->receipt_document_id ? '/api/v1/documents/'.$p->receipt_document_id.'/download' : null,
        ])];
    }

    public function store(Request $request, PaymentService $payments)
    {
        $data = $request->validate([
            'direction' => ['required', Rule::in(['received', 'made'])],
            'bank_account_id' => ['required', 'exists:accounts,id,book,'.\App\Support\Book::current()],
            'date' => ['required', 'date'], 'contact_id' => ['nullable', 'exists:contacts,id,book,'.\App\Support\Book::current()],
            'method' => ['nullable', Rule::in(['eft', 'cash', 'card', 'cheque', 'debit_order'])],
            'reference' => ['nullable', 'string', 'max:100'], 'memo' => ['nullable', 'string', 'max:255'],
            'allocations' => ['nullable', 'array'], 'allocations.*.id' => ['required', 'integer'], 'allocations.*.amount' => ['required', 'numeric', 'min:0.01'],
            'lines' => ['nullable', 'array'], 'lines.*.account_id' => ['required', 'exists:accounts,id,book,'.\App\Support\Book::current()],
            'lines.*.amount' => ['required', 'numeric', 'min:0.01'], 'lines.*.tax_rate_id' => ['nullable', 'exists:tax_rates,id'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
        ]);
        $p = $payments->record($data, $request->user());

        return ['id' => $p->id, 'number' => $p->number, 'amount' => $p->amount, 'journal_entry_id' => $p->journal_entry_id];
    }

    /** GET /finance/payments/{id} — everything the edit form needs, and what may not change. */
    public function show(Payment $payment, PaymentService $payments)
    {
        $s = $payments->snapshot($payment);
        $accounts = Account::whereIn('id', array_column($s['lines'], 'account_id'))->get()->keyBy('id');
        $docs = $payment->allocations()->with('document')->get()->keyBy('document_id');
        $s['lines'] = array_map(fn ($l) => $l + ['account' => ($a = $accounts->get($l['account_id'])) ? $a->code.' · '.$a->name : ''], $s['lines']);
        $s['allocations'] = array_map(fn ($a) => $a + ['number' => $docs[$a['id']]->document?->number,
            'max' => round(($docs[$a['id']]->document?->balanceDue() ?? 0) + $a['amount'], 2)], $s['allocations']);

        return ['id' => $payment->id, 'number' => $payment->number, 'direction' => $payment->direction, 'amount' => $payment->amount, 'status' => $payment->status,
            'contact' => $payment->contact?->name, 'bank_account' => $payment->bankAccount?->name, 'locks' => $payments->locks($payment)] + $s;
    }

    /** PUT /finance/payments/{id} — fields left out stay as they are. */
    public function update(Request $request, Payment $payment, PaymentService $payments)
    {
        $book = \App\Support\Book::current();
        $data = $request->validate([
            'bank_account_id' => ['sometimes', 'required', 'exists:accounts,id,book,'.$book],
            'date' => ['sometimes', 'required', 'date'], 'contact_id' => ['sometimes', 'nullable', 'exists:contacts,id,book,'.$book],
            'method' => ['sometimes', 'required', Rule::in(['eft', 'cash', 'card', 'cheque', 'debit_order'])],
            'reference' => ['sometimes', 'nullable', 'string', 'max:100'], 'memo' => ['sometimes', 'nullable', 'string', 'max:255'],
            'allocations' => ['sometimes', 'array'], 'allocations.*.id' => ['required', 'integer'], 'allocations.*.amount' => ['required', 'numeric', 'min:0.01'],
            'lines' => ['sometimes', 'array'], 'lines.*.account_id' => ['required', 'exists:accounts,id,book,'.$book],
            'lines.*.amount' => ['required', 'numeric', 'min:0.01'], 'lines.*.tax_rate_id' => ['nullable', 'exists:tax_rates,id'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
        ]);
        $p = $payments->update($payment, $data, $request->user());

        return ['id' => $p->id, 'number' => $p->number, 'amount' => $p->amount, 'journal_entry_id' => $p->journal_entry_id];
    }

    public function void(Payment $payment, PaymentService $payments)
    {
        abort_if($payment->status === 'void', 422, 'Already voided.');
        $payments->void($payment);

        return ['id' => $payment->id, 'status' => 'void'];
    }
}
