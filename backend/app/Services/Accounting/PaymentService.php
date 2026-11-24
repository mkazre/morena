<?php

namespace App\Services\Accounting;

use App\Models\Accounting\Account;
use App\Models\Accounting\BankTransaction;
use App\Models\Accounting\Bill;
use App\Models\Accounting\Invoice;
use App\Models\Accounting\JournalEntry;
use App\Models\Accounting\Payment;
use App\Models\Accounting\TaxRate;
use App\Models\RentalCharge;
use App\Models\User;
use App\Services\Rentals\TrustService;
use App\Support\Book;
use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Money in and out of bank accounts.
 *  - Against documents:  received → Dr Bank / Cr AR;   made → Dr AP / Cr Bank
 *  - Direct ("spend / receive money", e.g. bank charges, sundry income): lines are coded straight to accounts,
 *    VAT-inclusive amounts are split into net + VAT.
 */
class PaymentService
{
    public function __construct(private Ledger $ledger) {}

    /**
     * @param  array{direction:string, bank_account_id:int, date:string, contact_id?:?int, method?:string, reference?:?string,
     *               allocations?:array<int,array{type:string,id:int,amount:float}>,
     *               lines?:array<int,array{account_id:int,amount:float,tax_rate_id?:?int,description?:?string}>}  $data
     */
    public function record(array $data, ?User $by): Payment
    {
        $bank = Account::findOrFail($data['bank_account_id']);
        if ($bank->subtype !== 'bank') {
            throw ValidationException::withMessages(['bank_account_id' => 'Choose a bank, cash or card account.']);
        }
        $received = $data['direction'] === 'received';

        return DB::transaction(function () use ($data, $bank, $received, $by) {
            [$amount, $lines, $docs, $contactId] = ! empty($data['allocations'])
                ? $this->allocationLines($data, $received)
                : $this->directLines($data, $received);

            $payment = Payment::create([
                'direction' => $data['direction'], 'contact_id' => $contactId, 'bank_account_id' => $bank->id,
                'date' => $data['date'], 'amount' => $amount, 'method' => $data['method'] ?? 'eft',
                'reference' => $data['reference'] ?? null, 'created_by' => $by?->id,
            ]);
            $payment->update(['number' => \App\Support\Book::prefix($received ? 'RCT-' : 'PAY-').str_pad((string) $payment->id, 5, '0', STR_PAD_LEFT)]);

            $lines[] = ['account_id' => $bank->id, 'contact_id' => $payment->contact_id,
                'description' => ($received ? 'Received ' : 'Paid ').($data['reference'] ?? ''), ($received ? 'debit' : 'credit') => $amount];
            $entry = $this->ledger->post(
                ['date' => $payment->date, 'reference' => $payment->number, 'memo' => $data['memo'] ?? (($received ? 'Receipt ' : 'Payment ').$payment->number)],
                $lines, $payment, $by
            );
            $payment->update(['journal_entry_id' => $entry->id]);

            foreach ($docs as [$doc, $amt]) {
                $payment->allocations()->create(['document_type' => $doc::class, 'document_id' => $doc->id, 'amount' => $amt]);
                $doc->refreshPaymentStatus();
            }

            return $payment->load('allocations');
        });
    }

    /**
     * Edit a posted payment. The old journal is voided (it stays in the audit trail) and a corrected one is posted, so
     * the books always match the payment; its number, receipt and bank match are kept. Anything left out of $data stays
     * as it is. locks() says what can't change.
     *
     * @param  array{date?:string, bank_account_id?:int, contact_id?:?int, method?:string, reference?:?string, memo?:?string,
     *               lines?:array, allocations?:array<int,array{id:int,amount:float}>}  $data  allocations: id = the invoice / bill
     */
    public function update(Payment $payment, array $data, ?User $by): Payment
    {
        return DB::transaction(function () use ($payment, $data, $by) {
            $payment = Payment::lockForUpdate()->findOrFail($payment->id);
            $locks = $this->locks($payment);
            if ($locks['all']) {
                throw ValidationException::withMessages(['payment' => $locks['all']]);
            }
            $old = $this->snapshot($payment);
            $new = array_merge($old, array_intersect_key($data, $old));
            $new['date'] = Carbon::parse($new['date'])->toDateString();
            $new['bank_account_id'] = (int) $new['bank_account_id'];
            $new['contact_id'] = $new['contact_id'] ? (int) $new['contact_id'] : null;
            // A payment stays what it is: coded to accounts, or paying invoices / bills.
            $allocated = $old['allocations'] !== [];
            $new[$allocated ? 'lines' : 'allocations'] = [];
            if ($allocated) {
                $new['contact_id'] = $old['contact_id'];
                $ids = fn (array $rows) => collect($rows)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
                if ($ids($new['allocations']) !== $ids($old['allocations'])) {
                    throw ValidationException::withMessages(['allocations' => 'Only the amounts can change here. To pay a different invoice or bill, void this payment and record it again.']);
                }
            } elseif (! $new['lines']) {
                throw ValidationException::withMessages(['lines' => 'A payment needs at least one line.']);
            }
            $new['lines'] = array_map(fn ($l) => ['account_id' => (int) $l['account_id'], 'amount' => round((float) $l['amount'], 2),
                'tax_rate_id' => ! empty($l['tax_rate_id']) ? (int) $l['tax_rate_id'] : null, 'description' => $l['description'] ?? null], array_values($new['lines']));
            $this->assertAllowed($locks, $old, $new);

            $payment->method = $new['method'];
            if (Arr::except($new, 'method') != Arr::except($old, 'method')) {
                $this->repost($payment, $new, $by);
            }
            $payment->save();
            foreach ($payment->allocations()->with('document')->get() as $a) {
                $a->document?->refreshPaymentStatus();
            }

            return $payment->fresh(['allocations', 'journal']);
        });
    }

    private function assertAllowed(array $locks, array $old, array $new): void
    {
        $rows = fn (array $s) => [...$s['lines'], ...$s['allocations']];
        $total = fn (array $s) => array_sum(array_map(fn ($r) => Ledger::cents($r['amount']), $rows($s)));
        $coding = fn (array $s) => collect($rows($s))->map(fn ($r) => implode('|', [$r['account_id'] ?? $r['id'], Ledger::cents($r['amount']), $r['tax_rate_id'] ?? '']))->sort()->values()->all();
        $moved = $total($new) !== $total($old) || $new['bank_account_id'] !== $old['bank_account_id'];
        if ($locks['money'] && ($moved || $coding($new) !== $coding($old) || $new['contact_id'] !== $old['contact_id'])) {
            throw ValidationException::withMessages(['amount' => $locks['money']]);
        }
        if ($locks['bank'] && $moved) {
            throw ValidationException::withMessages(['amount' => $locks['bank']]);
        }
        if ($locks['date'] && $new['date'] !== $old['date']) {
            throw ValidationException::withMessages(['date' => $locks['date']]);
        }
        if (Account::findOrFail($new['bank_account_id'])->subtype !== 'bank') {
            throw ValidationException::withMessages(['bank_account_id' => 'Choose a bank, cash or card account.']);
        }
    }

    /** Void the payment's journal and post the corrected one. */
    private function repost(Payment $payment, array $new, ?User $by): void
    {
        $received = $payment->direction === 'received';
        if ($new['allocations']) {
            $given = collect($new['allocations'])->keyBy('id');
            $control = Account::system($received ? 'ar' : 'ap');
            $lines = [];
            foreach ($payment->allocations()->with('document')->get() as $i => $a) {
                $doc = $a->document;
                $amt = round((float) $given[$a->document_id]['amount'], 2);
                $room = round($doc->balanceDue() + $a->amount, 2);
                if ($amt <= 0 || $amt > $room + 0.004) {
                    throw ValidationException::withMessages(["allocations.$i" => "{$doc->number} can take from R0.01 up to R".number_format($room, 2).'.']);
                }
                $a->update(['amount' => $amt]);
                $lines[] = ['account_id' => $control->id, 'contact_id' => $doc->contact_id, 'description' => $doc->number, ($received ? 'credit' : 'debit') => $amt];
            }
            $amount = array_sum(array_map(fn ($r) => Ledger::cents($r['amount']), $new['allocations'])) / 100;
        } else {
            [$amount, $lines] = $this->directLines($new, $received);
        }
        $lines[] = ['account_id' => $new['bank_account_id'], 'contact_id' => $new['contact_id'],
            'description' => ($received ? 'Received ' : 'Paid ').($new['reference'] ?? ''), ($received ? 'debit' : 'credit') => $amount];

        $was = $payment->journal;
        $this->ledger->void($was);
        $entry = $this->ledger->post(['date' => $new['date'], 'reference' => $payment->number,
            'memo' => $new['memo'] ?: (($received ? 'Receipt ' : 'Payment ').$payment->number)], $lines, $payment, $by);
        BankTransaction::where('journal_entry_id', $was->id)->update(['journal_entry_id' => $entry->id]);
        $payment->fill(['date' => $new['date'], 'bank_account_id' => $new['bank_account_id'], 'contact_id' => $new['contact_id'],
            'reference' => $new['reference'], 'amount' => $amount, 'journal_entry_id' => $entry->id]);
    }

    /** The payment as the edit form shows it: what was entered, read back from its journal (VAT put back into each line). */
    public function snapshot(Payment $payment): array
    {
        $allocations = $payment->allocations()->get()->map(fn ($a) => ['id' => (int) $a->document_id, 'amount' => $a->amount])->all();
        $lines = [];
        if ($payment->journal && ! $allocations) {
            $side = $payment->direction === 'received' ? 'credit' : 'debit';
            foreach ($payment->journal->lines()->orderBy('id')->get()->slice(0, -1) as $l) { // the last line is always the bank
                if ($l->tax_base !== null && $l->description === 'VAT' && $lines) {
                    $k = array_key_last($lines);
                    $lines[$k]['amount'] = round($lines[$k]['amount'] + $l->$side, 2);
                } else {
                    $lines[] = ['account_id' => (int) $l->account_id, 'amount' => $l->$side, 'tax_rate_id' => $l->tax_rate_id ? (int) $l->tax_rate_id : null, 'description' => $l->description];
                }
            }
        }

        return ['date' => $payment->date->toDateString(), 'bank_account_id' => (int) $payment->bank_account_id,
            'contact_id' => $payment->contact_id ? (int) $payment->contact_id : null, 'method' => $payment->method,
            'reference' => $payment->reference, 'memo' => $payment->journal?->memo, 'lines' => $lines, 'allocations' => $allocations];
    }

    /**
     * What can't be edited, each with the reason (null = free):
     *  all = nothing; money = amounts, accounts, contact and bank account; bank = total and bank account; date = the date.
     *
     * @return array{all:?string, money:?string, bank:?string, date:?string}
     */
    public function locks(Payment $payment): array
    {
        $entry = $payment->journal;
        $all = match (true) {
            $payment->status === 'void' => 'This payment was voided, so it can no longer be edited.',
            ! $entry || $entry->status !== 'posted' => 'The journal of this payment is no longer posted. Void the payment and record it again.',
            JournalEntry::where('reverses_id', $entry->id)->where('status', 'posted')->exists() => 'The journal of this payment was reversed, so it can no longer be edited. Void the reversal first.',
            default => null,
        };
        if ($all) {
            return ['all' => $all, 'money' => null, 'bank' => null, 'date' => null];
        }

        // Money the rentals module moved: its own records (payouts, fees, refunds) must keep agreeing with the books.
        $invoices = $payment->allocations()->where('document_type', Invoice::class)->with('document')->get()->pluck('document')->filter();
        $kind = RentalCharge::where('payment_id', $payment->id)->value('kind');
        $money = match (true) {
            $kind === 'deposit_refund' => 'This deposit refund was made from the rental.',
            $kind !== null => 'This landlord payout was made from the rental.',
            RentalCharge::whereIn('invoice_id', $invoices->pluck('id'))->where('fee_taken', true)->exists() => 'The management fee on this rent has already been taken.',
            $invoices->contains(fn ($i) => $i->notes === TrustService::FEE_NOTE) => 'This is the agency fee moved over from the trust account.',
            Book::current() === 'trust' && $entry->lines()->where('account_id', Account::system('agency_fees_due')->id)->exists() => 'This moves agency fees out of the trust account.',
            default => null,
        };
        $statement = BankTransaction::where('journal_entry_id', $entry->id)->pluck('status');
        $reconciled = $statement->contains('reconciled');

        return [
            'all' => null,
            'money' => $money ? $money.' Its amount, accounts, contact and bank account must stay as they are.' : null,
            'bank' => match (true) {
                $reconciled => 'This payment is reconciled with the bank statement, so its amount, bank account and date must stay as they are.',
                $statement->contains('matched') => 'This payment is matched to a bank statement line. Unmatch it under Banking first to change its amount or bank account.',
                default => null,
            },
            'date' => $reconciled ? 'This payment is reconciled with the bank statement, so its date must stay as it is.' : null,
        ];
    }

    public function void(Payment $payment): Payment
    {
        return DB::transaction(function () use ($payment) {
            if ($payment->journal) {
                $this->ledger->void($payment->journal);
            }
            $payment->update(['status' => 'void']);
            foreach ($payment->allocations()->with('document')->get() as $a) {
                $a->document?->refreshPaymentStatus();
            }

            return $payment;
        });
    }

    private function allocationLines(array $data, bool $received): array
    {
        $control = Account::system($received ? 'ar' : 'ap');
        $class = $received ? Invoice::class : Bill::class;
        $lines = [];
        $docs = [];
        $total = 0;
        foreach ($data['allocations'] as $i => $a) {
            $doc = $class::findOrFail($a['id']);
            $amt = round((float) $a['amount'], 2);
            if (! in_array($doc->status, ['approved', 'partial'], true)) {
                throw ValidationException::withMessages(["allocations.$i" => "{$doc->number} is not awaiting payment."]);
            }
            if ($amt <= 0 || $amt > $doc->balanceDue() + 0.004) {
                throw ValidationException::withMessages(["allocations.$i" => "{$doc->number} only has R".number_format($doc->balanceDue(), 2).' outstanding.']);
            }
            if (! empty($data['contact_id']) && (int) $data['contact_id'] !== $doc->contact_id) {
                throw ValidationException::withMessages(["allocations.$i" => "{$doc->number} belongs to a different contact."]);
            }
            $data['contact_id'] ??= $doc->contact_id;
            $lines[] = ['account_id' => $control->id, 'contact_id' => $doc->contact_id, 'description' => $doc->number,
                ($received ? 'credit' : 'debit') => $amt];
            $docs[] = [$doc, $amt];
            $total += Ledger::cents($amt);
        }

        return [$total / 100, $lines, $docs, $data['contact_id'] ?? null];
    }

    private function directLines(array $data, bool $received): array
    {
        if (empty($data['lines'])) {
            throw ValidationException::withMessages(['lines' => 'Add at least one line, or choose invoices/bills to pay.']);
        }
        $rates = TaxRate::all()->keyBy('id');
        $vatAccount = Account::system($received ? 'vat_output' : 'vat_input');
        $side = $received ? 'credit' : 'debit';
        $lines = [];
        $total = 0;
        foreach ($data['lines'] as $l) {
            $gross = Ledger::cents($l['amount']);
            $rate = $rates->get($l['tax_rate_id'] ?? 0)?->rate ?? 0;
            $vat = $rate > 0 ? (int) round($gross * $rate / (100 + $rate)) : 0; // amounts entered VAT-inclusive
            $lines[] = ['account_id' => $l['account_id'], 'contact_id' => $data['contact_id'] ?? null, 'tax_rate_id' => $l['tax_rate_id'] ?? null,
                'description' => $l['description'] ?? null, $side => ($gross - $vat) / 100];
            if ($vat) {
                $lines[] = ['account_id' => $vatAccount->id, 'contact_id' => $data['contact_id'] ?? null, 'tax_rate_id' => $l['tax_rate_id'],
                    'description' => 'VAT', $side => $vat / 100, 'tax_base' => ($gross - $vat) / 100];
            }
            $total += $gross;
        }

        return [$total / 100, $lines, [], $data['contact_id'] ?? null];
    }
}
