<?php

namespace App\Services\Rentals;

use App\Models\Accounting\Account;
use App\Models\Accounting\Contact;
use App\Models\Accounting\Invoice;
use App\Models\Accounting\JournalLine;
use App\Models\Accounting\TaxRate;
use App\Models\Rental;
use App\Models\RentalCharge;
use App\Models\User;
use App\Services\Accounting\DocumentService;
use App\Services\Accounting\Ledger;
use App\Services\Accounting\PaymentService;
use App\Support\Book;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Rental money through the trust account (Property Practitioners Act s.54) and the agency's own rentals books:
 *  - Rent invoice (trust):       Dr Tenant rent receivable (tenant) / Cr Held for landlords (landlord)
 *  - Deposit invoice (trust):    Dr Tenant rent receivable (tenant) / Cr Tenant deposits held (tenant)
 *  - Tenant pays (trust):        the normal "Receive payment" on the invoice — Dr Trust bank / Cr receivable
 *  - Pay landlord (trust):       fees: Dr Held for landlords / Cr Fees due to agency; payout: Dr Held for landlords / Cr Trust bank
 *    and the fees move to the agency: Trust Dr Fees due / Cr Trust bank — Rentals books: fee tax invoice to the landlord,
 *    received into the rentals business account (income + VAT output).
 *  - Deposit interest (trust):   Dr Trust investment / Cr Interest due to tenants (per tenant, pro-rata)
 *  - Deposit refund (trust):     deductions Dr Deposits held / Cr Held for landlords; refund Dr Deposits + interest / Cr Trust bank
 */
class TrustService
{
    /** On the agency's fee invoices; also how PaymentService recognises them (their receipts mirror a trust transfer). */
    public const FEE_NOTE = 'Deducted from rent collected on your behalf (trust account).';

    public function __construct(private DocumentService $docs, private PaymentService $payments, private Ledger $ledger, private RentalService $rentals) {}

    /** Tenant + landlord in the trust account and the landlord as a customer of the agency — created or kept up to date. */
    public function ensureParties(Rental $rental): Rental
    {
        $sync = function (?int $id, string $type, ?string $name, ?string $email, ?string $phone) {
            if (! $name) {
                return $id;
            }
            $c = $id ? Contact::find($id) : null;
            $c ??= new Contact(['type' => $type]);
            $c->fill(['name' => $name, 'email' => $email, 'phone' => $phone])->save();

            return $c->id;
        };
        $ids = Book::run('trust', fn () => [
            'tenant_contact_id' => $sync($rental->tenant_contact_id, 'customer', $rental->tenant_name, $rental->tenant_email, $rental->tenant_phone),
            'landlord_contact_id' => $sync($rental->landlord_contact_id, 'supplier', $rental->landlord_name, $rental->landlord_email, $rental->landlord_phone),
        ]);
        $ids['agency_contact_id'] = Book::run('rentals', fn () => $sync($rental->agency_contact_id, 'customer', $rental->landlord_name, $rental->landlord_email, $rental->landlord_phone));
        $rental->forceFill($ids)->saveQuietly();

        return $rental;
    }

    private function needParties(Rental $rental, bool $tenant = true): void
    {
        if (! $rental->landlord_name || ($tenant && ! $rental->tenant_name)) {
            throw ValidationException::withMessages(['rental' => 'Capture the landlord'.($tenant ? ' and tenant' : '').' on the rental first.']);
        }
        $this->ensureParties($rental);
    }

    // ---- Charging the tenant ------------------------------------------------------------------

    /** Rent for a month (YYYY-MM), with the yearly escalation from the lease start. Returns null if already billed. */
    public function billRent(Rental $rental, string $period, ?User $by): ?RentalCharge
    {
        $this->needParties($rental);
        if ($rental->monthly_rent <= 0) {
            throw ValidationException::withMessages(['monthly_rent' => 'Set the monthly rent first.']);
        }
        if ($this->activeCharge($rental, 'rent', $period)) {
            return null;
        }
        $month = Carbon::parse($period.'-01');
        $amount = $this->rentFor($rental, $month);
        $due = $month->copy()->day(min($rental->rent_due_day ?: 1, $month->daysInMonth));

        return $this->invoiceTenant($rental, 'rent', $amount, $period, $month->toDateString(), $due->toDateString(),
            'Rent '.$month->format('F Y').' — '.$rental->title(), 'landlord_payable', $rental->landlord_contact_id, $by);
    }

    public function billDeposit(Rental $rental, ?float $amount, ?string $date, ?User $by): RentalCharge
    {
        $this->needParties($rental);
        $amount = round($amount ?? $rental->deposit, 2);
        if ($amount <= 0) {
            throw ValidationException::withMessages(['deposit' => 'Set the deposit amount first.']);
        }
        $date ??= now()->toDateString();

        return $this->invoiceTenant($rental, 'deposit', $amount, null, $date, $date, 'Deposit — '.$rental->title(), 'tenant_deposits', $rental->tenant_contact_id, $by);
    }

    private function invoiceTenant(Rental $rental, string $kind, float $amount, ?string $period, string $date, string $due, string $what, string $account, ?int $partyId, ?User $by): RentalCharge
    {
        return DB::transaction(fn () => Book::run('trust', function () use ($rental, $kind, $amount, $period, $date, $due, $what, $account, $partyId, $by) {
            $inv = $this->docs->save(new Invoice, ['contact_id' => $rental->tenant_contact_id, 'date' => $date, 'due_date' => $due,
                'reference' => $rental->reference, 'notes' => 'Please pay into the trust account using '.$rental->reference.' as reference.',
                'lines' => [['description' => $what, 'quantity' => 1, 'unit_price' => $amount, 'account_id' => Account::system($account)->id,
                    'tax_rate_id' => TaxRate::where('code', 'NONE')->value('id'), 'contact_id' => $partyId]]], $by);
            $this->docs->approve($inv, $by);
            $charge = $rental->charges()->create(['kind' => $kind, 'period' => $period, 'amount' => $amount, 'invoice_id' => $inv->id, 'created_by' => $by?->id]);
            $this->rentals->log($rental, $by, RentalCharge::KINDS[$kind].' invoiced in the trust account: '.$inv->number.' R'.number_format($amount, 2));

            return $charge;
        }));
    }

    public function rentFor(Rental $rental, Carbon $month): float
    {
        $rent = $rental->monthly_rent;
        if ($rental->escalation_percent && $rental->lease_start) {
            $years = max(0, (int) floor($rental->lease_start->diffInMonths($month->copy()->endOfMonth()) / 12));
            $rent *= (1 + $rental->escalation_percent / 100) ** $years;
        }

        return round($rent, 2);
    }

    private function activeCharge(Rental $rental, string $kind, ?string $period): ?RentalCharge
    {
        return $rental->charges()->where('kind', $kind)->when($period, fn ($q) => $q->where('period', $period))->with('invoice')->get()
            ->first(fn ($c) => ! $c->invoice || $c->invoice->status !== 'void');
    }

    /** Daily job: this month's rent for every active, managed lease that has started and not ended. */
    public static function billDueRent(): int
    {
        $svc = app(self::class);
        $period = now()->format('Y-m');
        $n = 0;
        Rental::where('status', 'active')->where('mandate_type', 'managed')->where('monthly_rent', '>', 0)
            ->whereNotNull('tenant_name')->whereNotNull('landlord_name')
            ->where(fn ($q) => $q->whereNull('lease_start')->orWhere('lease_start', '<=', now()->endOfMonth()->toDateString()))
            ->where(fn ($q) => $q->whereNull('lease_end')->orWhere('lease_end', '>=', now()->startOfMonth()->toDateString()))
            ->get()->each(function ($r) use ($svc, $period, &$n) {
                rescue(function () use ($svc, $r, $period, &$n) {
                    if ($svc->billRent($r, $period, null)) {
                        $n++;
                    }
                });
            });

        return $n;
    }

    // ---- Balances -----------------------------------------------------------------------------

    /** Credit balance of a trust liability account for one party (posted entries only). */
    public function balance(string $systemKey, ?int $contactId): float
    {
        if (! $contactId) {
            return 0.0;
        }

        return Book::run('trust', function () use ($systemKey, $contactId) {
            $q = JournalLine::query()->where('account_id', Account::system($systemKey)->id)->where('contact_id', $contactId)
                ->whereHas('entry', fn ($e) => $e->where('status', 'posted'));

            return round((float) $q->sum('credit') - (float) $q->sum('debit'), 2);
        });
    }

    /** What the tenant still owes (rent and deposit invoices not yet paid). */
    public function arrears(Rental $rental): float
    {
        if (! $rental->tenant_contact_id) {
            return 0.0;
        }

        return Book::run('trust', fn () => round(Invoice::where('contact_id', $rental->tenant_contact_id)->whereIn('status', ['approved', 'partial'])
            ->get()->sum(fn ($i) => $i->balanceDue()), 2));
    }

    /**
     * Fees the agency takes from the landlord's money now (incl. VAT): the management fee on rent collected, then as much of
     * the letting fee as the landlord's balance allows — the rest is recovered from the next rent (common SA practice).
     */
    public function feesDue(Rental $rental, ?float $held = null): array
    {
        $held ??= $this->balance('landlord_payable', $rental->landlord_contact_id);
        $vat = $rental->fees_vatable ? (float) (TaxRate::where('code', 'STD')->value('rate') ?? 15) : 0;
        $rent = $rental->charges()->where('kind', 'rent')->where('fee_taken', false)->with('invoice')->get()
            ->filter(fn ($c) => $c->invoice && $c->invoice->status === 'paid');
        $mgmt = round($rent->sum('amount') * $rental->management_fee_percent / 100, 2);
        // The letting fee is earned once the tenant has paid in (first rent or deposit).
        $paidIn = $rental->charges()->whereIn('kind', ['rent', 'deposit'])->with('invoice')->get()->contains(fn ($c) => $c->invoice && in_array($c->invoice->status, ['paid', 'partial'], true));
        $lettingLeft = $paidIn ? round(max(0, $rental->lettingFee() - (float) $rental->letting_fee_taken), 2) : 0.0;
        $room = max(0, floor($held / (1 + $vat / 100) * 100) / 100 - $mgmt); // excl. VAT, after the management fee
        $letting = round(min($lettingLeft, $room), 2);

        return ['management' => $mgmt, 'letting' => $letting, 'letting_outstanding' => round($lettingLeft - $letting, 2), 'vat_rate' => $vat,
            'vat' => round(($mgmt + $letting) * $vat / 100, 2), 'total' => round(($mgmt + $letting) * (1 + $vat / 100), 2),
            'rent_charge_ids' => $rent->pluck('id')->all()];
    }

    public function summary(Rental $rental): array
    {
        $held = $this->balance('landlord_payable', $rental->landlord_contact_id);
        $fees = $this->feesDue($rental, $held);

        return ['landlord_balance' => $held, 'deposit_held' => $this->balance('tenant_deposits', $rental->tenant_contact_id),
            'deposit_interest' => $this->balance('deposit_interest', $rental->tenant_contact_id), 'arrears' => $this->arrears($rental),
            'fees_due' => $fees, 'payable_to_landlord' => round(max(0, $held - $fees['total']), 2)];
    }

    // ---- Paying the landlord ------------------------------------------------------------------

    /**
     * Take the agency's fees from the landlord's money, move them to the rentals business account (with a tax invoice in
     * the rentals books), and pay the landlord (all of what is left, or $amount).
     */
    public function payLandlord(Rental $rental, string $date, ?float $amount, ?User $by, ?string $reference = null): array
    {
        $this->needParties($rental, false);
        $held = $this->balance('landlord_payable', $rental->landlord_contact_id);
        $fees = $this->feesDue($rental, $held);
        if ($fees['total'] > $held + 0.004) {
            throw ValidationException::withMessages(['amount' => 'The landlord only has R'.number_format($held, 2).' in trust — not enough for fees of R'.number_format($fees['total'], 2).'.']);
        }
        $available = round($held - $fees['total'], 2);
        $amount = $amount === null ? $available : round($amount, 2);
        if ($amount > $available + 0.004) {
            throw ValidationException::withMessages(['amount' => 'Only R'.number_format($available, 2).' is available to pay the landlord after fees.']);
        }
        if ($amount <= 0 && $fees['total'] <= 0) {
            throw ValidationException::withMessages(['amount' => 'There is nothing to pay out for this landlord yet.']);
        }

        return DB::transaction(function () use ($rental, $date, $amount, $fees, $by, $reference) {
            $out = ['fees' => $fees['total'], 'paid' => $amount];
            if ($fees['total'] > 0) {
                $this->takeFees($rental, $date, $fees, $by);
            }
            if ($amount > 0) {
                $payment = Book::run('trust', fn () => $this->payments->record(['direction' => 'made', 'bank_account_id' => Account::system('bank_main')->id,
                    'date' => $date, 'contact_id' => $rental->landlord_contact_id, 'reference' => $reference ?: $rental->reference,
                    'memo' => 'Paid to landlord — '.$rental->title(), 'lines' => [['account_id' => Account::system('landlord_payable')->id, 'amount' => $amount, 'description' => 'Landlord payout '.$rental->reference]]], $by));
                $rental->charges()->create(['kind' => 'landlord_payout', 'amount' => $amount, 'payment_id' => $payment->id, 'created_by' => $by?->id]);
                $this->rentals->log($rental, $by, 'Paid the landlord R'.number_format($amount, 2).' from the trust account ('.$payment->number.')');
                $out['payment'] = $payment->number;
            }

            return $out;
        });
    }

    private function takeFees(Rental $rental, string $date, array $fees, ?User $by): void
    {
        $label = collect(['management' => 'management fee', 'letting' => 'letting fee'])->filter(fn ($l, $k) => $fees[$k] > 0)->implode(' + ');
        // 1. Trust: the landlord's money now owed to the agency.
        $entry = Book::run('trust', fn () => $this->ledger->post(['date' => $date, 'reference' => $rental->reference, 'memo' => ucfirst($label).' — '.$rental->title()], [
            ['account_id' => Account::system('landlord_payable')->id, 'contact_id' => $rental->landlord_contact_id, 'debit' => $fees['total'], 'description' => ucfirst($label).' incl. VAT'],
            ['account_id' => Account::system('agency_fees_due')->id, 'credit' => $fees['total'], 'description' => ucfirst($label).' '.$rental->reference],
        ], $rental, $by));
        // 2. Rentals books: the tax invoice to the landlord, paid by the transfer from trust.
        Book::run('rentals', function () use ($rental, $date, $fees, $by) {
            $std = $fees['vat_rate'] > 0 ? TaxRate::where('code', 'STD')->value('id') : TaxRate::where('code', 'NONE')->value('id');
            $lines = [];
            if ($fees['management'] > 0) {
                $lines[] = ['description' => 'Management fee ('.rtrim(rtrim(number_format($rental->management_fee_percent, 2), '0'), '.').'% of rent collected) — '.$rental->title(), 'quantity' => 1,
                    'unit_price' => $fees['management'], 'account_id' => Account::system('management_fees')->id, 'tax_rate_id' => $std];
            }
            if ($fees['letting'] > 0) {
                $lines[] = ['description' => 'Letting fee — '.$rental->title(), 'quantity' => 1, 'unit_price' => $fees['letting'],
                    'account_id' => Account::system('commission_income')->id, 'tax_rate_id' => $std];
            }
            $inv = $this->docs->save(new Invoice, ['contact_id' => $rental->agency_contact_id, 'date' => $date, 'due_date' => $date, 'reference' => $rental->reference,
                'notes' => self::FEE_NOTE, 'lines' => $lines], $by);
            $this->docs->approve($inv, $by);
            $this->payments->record(['direction' => 'received', 'bank_account_id' => Account::system('bank_main')->id, 'date' => $date,
                'contact_id' => $rental->agency_contact_id, 'reference' => 'Trust transfer '.$rental->reference,
                'allocations' => [['type' => 'invoice', 'id' => $inv->id, 'amount' => $inv->total]]], $by);
        });
        // 3. Trust: the money leaves the trust bank for the business account.
        Book::run('trust', fn () => $this->payments->record(['direction' => 'made', 'bank_account_id' => Account::system('bank_main')->id, 'date' => $date,
            'reference' => 'Fees '.$rental->reference, 'memo' => 'Fees transferred to the rentals business account — '.$rental->title(),
            'lines' => [['account_id' => Account::system('agency_fees_due')->id, 'amount' => $fees['total'], 'description' => ucfirst($label)]]], $by));

        if ($fees['management'] > 0) {
            $rental->charges()->create(['kind' => 'management_fee', 'amount' => round($fees['management'] * (1 + $fees['vat_rate'] / 100), 2), 'journal_entry_id' => $entry->id, 'created_by' => $by?->id]);
            RentalCharge::whereIn('id', $fees['rent_charge_ids'])->update(['fee_taken' => true]);
        }
        if ($fees['letting'] > 0) {
            $rental->charges()->create(['kind' => 'letting_fee', 'amount' => round($fees['letting'] * (1 + $fees['vat_rate'] / 100), 2), 'journal_entry_id' => $entry->id, 'created_by' => $by?->id]);
            $taken = round((float) $rental->letting_fee_taken + $fees['letting'], 2);
            $rental->forceFill(['letting_fee_taken' => $taken, 'letting_fee_charged' => $taken + 0.004 >= $rental->lettingFee()])->saveQuietly();
        }
        $this->rentals->log($rental, $by, ucfirst($label).' of R'.number_format($fees['total'], 2).' taken and moved to the rentals business account');
    }

    // ---- Deposits -----------------------------------------------------------------------------

    /** Interest earned on the deposit investment, shared pro-rata over each tenant's deposit held. */
    public function allocateInterest(string $date, float $amount, ?User $by): array
    {
        return DB::transaction(fn () => Book::run('trust', function () use ($date, $amount, $by) {
            $deposits = Account::system('tenant_deposits');
            $held = JournalLine::query()->where('account_id', $deposits->id)->whereNotNull('contact_id')
                ->whereHas('entry', fn ($e) => $e->where('status', 'posted')->where('date', '<=', $date))
                ->selectRaw('contact_id, SUM(credit) - SUM(debit) as bal')->groupBy('contact_id')->get()
                ->filter(fn ($r) => $r->bal > 0.004);
            $total = $held->sum('bal');
            if ($total <= 0) {
                throw ValidationException::withMessages(['amount' => 'No tenant deposits are held, so there is no one to give interest to.']);
            }
            $cents = Ledger::cents($amount);
            $lines = [];
            $given = 0;
            foreach ($held->values() as $i => $r) {
                $share = $i === $held->count() - 1 ? $cents - $given : (int) floor($cents * $r->bal / $total);
                $given += $share;
                if ($share > 0) {
                    $lines[] = ['account_id' => Account::system('deposit_interest')->id, 'contact_id' => $r->contact_id, 'credit' => $share / 100, 'description' => 'Interest on deposit'];
                }
            }
            $lines[] = ['account_id' => Account::system('trust_investment')->id, 'debit' => $amount, 'description' => 'Interest earned on deposit investment'];
            $entry = $this->ledger->post(['date' => $date, 'memo' => 'Interest on tenant deposits (shared pro-rata over '.$held->count().' deposits)'], $lines, null, $by);
            Rental::whereIn('tenant_contact_id', $held->pluck('contact_id'))->get()->each(fn ($r) => $r->charges()->create(['kind' => 'deposit_interest',
                'amount' => collect($lines)->firstWhere('contact_id', $r->tenant_contact_id)['credit'] ?? 0, 'journal_entry_id' => $entry->id, 'created_by' => $by?->id]));

            return ['journal' => $entry->number, 'tenants' => $held->count()];
        }));
    }

    /** Refund the deposit plus interest, less deductions (which go to the landlord). */
    public function refundDeposit(Rental $rental, string $date, float $deductions, ?string $note, ?User $by): array
    {
        $this->needParties($rental);
        $deposit = $this->balance('tenant_deposits', $rental->tenant_contact_id);
        $interest = $this->balance('deposit_interest', $rental->tenant_contact_id);
        $deductions = round($deductions, 2);
        if ($deposit <= 0 && $interest <= 0) {
            throw ValidationException::withMessages(['deductions' => 'No deposit is held in trust for this tenant.']);
        }
        if ($deductions < 0 || $deductions > $deposit + 0.004) {
            throw ValidationException::withMessages(['deductions' => 'Deductions can be from R0 up to the deposit held (R'.number_format($deposit, 2).').']);
        }

        return DB::transaction(fn () => Book::run('trust', function () use ($rental, $date, $deposit, $interest, $deductions, $note, $by) {
            if ($deductions > 0) {
                $this->ledger->post(['date' => $date, 'reference' => $rental->reference, 'memo' => 'Deposit deductions — '.($note ?: $rental->title())], [
                    ['account_id' => Account::system('tenant_deposits')->id, 'contact_id' => $rental->tenant_contact_id, 'debit' => $deductions, 'description' => 'Deductions from deposit'],
                    ['account_id' => Account::system('landlord_payable')->id, 'contact_id' => $rental->landlord_contact_id, 'credit' => $deductions, 'description' => 'Deposit deductions '.($note ?: '')],
                ], $rental, $by);
            }
            $lines = array_values(array_filter([
                $deposit - $deductions > 0.004 ? ['account_id' => Account::system('tenant_deposits')->id, 'amount' => round($deposit - $deductions, 2), 'description' => 'Deposit refund'] : null,
                $interest > 0.004 ? ['account_id' => Account::system('deposit_interest')->id, 'amount' => $interest, 'description' => 'Interest on deposit'] : null,
            ]));
            $refund = round(collect($lines)->sum('amount'), 2);
            $payment = $lines ? $this->payments->record(['direction' => 'made', 'bank_account_id' => Account::system('bank_main')->id, 'date' => $date,
                'contact_id' => $rental->tenant_contact_id, 'reference' => 'Deposit '.$rental->reference, 'memo' => 'Deposit refund — '.$rental->title(), 'lines' => $lines], $by) : null;
            $rental->charges()->create(['kind' => 'deposit_refund', 'amount' => $refund, 'payment_id' => $payment?->id, 'created_by' => $by?->id]);
            $this->rentals->log($rental, $by, 'Deposit refunded: R'.number_format($refund, 2).($deductions > 0 ? ' (R'.number_format($deductions, 2).' deducted for the landlord)' : ''));

            return ['refund' => $refund, 'deductions' => $deductions, 'payment' => $payment?->number];
        }));
    }

    // ---- Trust overview -----------------------------------------------------------------------

    /** Trust bank vs what is owed to others — they must always be equal. */
    public function overview(): array
    {
        return Book::run('trust', function () {
            $posted = fn ($q) => $q->where('status', 'posted');
            $bal = fn (Account $a) => round((float) JournalLine::where('account_id', $a->id)->whereHas('entry', $posted)->sum('debit')
                - (float) JournalLine::where('account_id', $a->id)->whereHas('entry', $posted)->sum('credit'), 2);
            $accounts = Account::orderBy('code')->get();
            $assets = $accounts->whereIn('type', ['asset'])->map(fn ($a) => ['code' => $a->code, 'name' => $a->name, 'balance' => $bal($a), 'bank' => $a->subtype === 'bank'])->values();
            $owed = $accounts->where('type', 'liability')->map(fn ($a) => ['code' => $a->code, 'name' => $a->name, 'balance' => -$bal($a)])->values();
            $bank = round($assets->where('bank', true)->sum('balance'), 2);
            $receivable = round($assets->where('bank', false)->sum('balance'), 2);
            $liabilities = round($owed->sum('balance'), 2);

            return ['bank' => $bank, 'receivable' => $receivable, 'liabilities' => $liabilities, 'difference' => round($bank + $receivable - $liabilities, 2),
                'assets' => $assets, 'owed' => $owed];
        });
    }
}
