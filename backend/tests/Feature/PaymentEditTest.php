<?php

namespace Tests\Feature;

use App\Models\Accounting\Account;
use App\Models\Accounting\AccountingSetting;
use App\Models\Accounting\BankTransaction;
use App\Models\Accounting\Contact;
use App\Models\Accounting\Invoice;
use App\Models\Accounting\JournalEntry;
use App\Models\Accounting\Payment;
use App\Models\Accounting\TaxRate;
use App\Models\AuditLog;
use App\Services\Accounting\DocumentService;
use App\Services\Accounting\Reports;
use App\Support\Book;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Editing a line under Payments & Expenses, in all three sets of books. */
class PaymentEditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        $this->withHeader('Referer', 'http://localhost:8000/auth/Login.html');
        $this->actingAs($this->makeUser('finance'));
    }

    private function book(string $book): static
    {
        return $this->withHeader('X-Book', $book);
    }

    private function acc(string $book, string $key): int
    {
        return Book::run($book, fn () => Account::system($key)->id);
    }

    private function bal(string $book, string $key): float
    {
        return Book::run($book, fn () => app(Reports::class)->balance(Account::system($key)));
    }

    private function balanced(string $book): void
    {
        $tb = Book::run($book, fn () => app(Reports::class)->trialBalance(now()->toDateString()));
        $this->assertEquals($tb['total_debit'], $tb['total_credit']);
    }

    private function std(): int
    {
        return TaxRate::where('code', 'STD')->value('id');
    }

    private function receive(string $book): int
    {
        return $this->book($book)->postJson('/api/v1/finance/payments', ['direction' => 'received', 'bank_account_id' => $this->acc($book, 'bank_main'), 'date' => '2026-09-05',
            'reference' => 'Old ref', 'memo' => 'Sundry', 'lines' => [['account_id' => $this->acc($book, $book === 'trust' ? 'landlord_payable' : 'commission_income'),
                'amount' => 1150, 'tax_rate_id' => $book === 'trust' ? null : $this->std(), 'description' => 'Sundry']]])->assertSuccessful()->json('id');
    }

    public function test_a_direct_payment_is_edited_in_every_set_of_books(): void
    {
        foreach (['sales', 'rentals', 'trust'] as $book) {
            $this->book($book)->getJson('/api/v1/finance/accounts')->assertOk();
            $id = $this->receive($book);
            $vat = $book === 'trust' ? 0 : 150;
            $p = $this->book($book)->getJson("/api/v1/finance/payments/$id")->assertOk()->json();
            $this->assertEquals(1150, $p['lines'][0]['amount']); // VAT put back
            $this->assertSame('Sundry', $p['memo']);
            $this->assertSame(['all' => null, 'money' => null, 'bank' => null, 'date' => null], $p['locks']);
            if ($vat) {
                $this->assertEquals($vat, $this->bal($book, 'vat_output'));
            }

            $contact = Book::run($book, fn () => Contact::create(['name' => 'Vorster Inc', 'type' => 'customer'])->id);
            $out = $this->book($book)->putJson("/api/v1/finance/payments/$id", ['date' => '2026-09-06', 'contact_id' => $contact, 'method' => 'card', 'reference' => 'New ref',
                'memo' => 'Corrected', 'lines' => [['amount' => 2300] + $p['lines'][0]]])->assertOk()->json();

            $this->assertSame($p['number'], $out['number']);
            $this->assertEquals(2300, $this->bal($book, 'bank_main'));
            if ($vat) {
                $this->assertEquals($vat * 2, $this->bal($book, 'vat_output'));
            }
            $this->balanced($book);
            $row = collect($this->book($book)->getJson('/api/v1/finance/payments')->json('data'))->firstWhere('id', $id);
            $this->assertSame(['2026-09-06', 'Vorster Inc', 'card', 'New ref'], [$row['date'], $row['contact'], $row['method'], $row['reference']]);
            Book::run($book, function () use ($id) {
                $entries = JournalEntry::where('source_type', Payment::class)->where('source_id', $id)->orderBy('id')->get();
                $this->assertSame(['void', 'posted'], $entries->pluck('status')->all());
                $this->assertSame('Corrected', $entries[1]->memo);
            });
            // The other actions on a line work in this set of books too.
            $this->book($book)->getJson('/api/v1/finance/journals/'.$out['journal_entry_id'])->assertOk();
            $spare = $this->receive($book);
            $this->book($book)->postJson("/api/v1/finance/payments/$spare/void")->assertOk();
            // Out of reach from another set of books.
            $other = $book === 'sales' ? 'trust' : 'sales';
            $this->book($other)->getJson("/api/v1/finance/payments/$id")->assertNotFound();
            $this->book($other)->putJson("/api/v1/finance/payments/$id", ['reference' => 'x'])->assertNotFound();
        }
        $this->assertTrue(AuditLog::where('event', 'updated')->where('label', 'like', 'Payment %')->get()->contains(fn ($l) => isset($l->changes['amount'])));
    }

    public function test_saving_unchanged_leaves_the_journal_alone_and_lines_can_be_recoded(): void
    {
        $adverts = Account::where('code', '6000')->value('id');
        $other = Account::where('type', 'expense')->where('id', '!=', $adverts)->whereNull('system_key')->value('id');
        $id = $this->book('sales')->postJson('/api/v1/finance/payments', ['direction' => 'made', 'bank_account_id' => $this->acc('sales', 'bank_main'), 'date' => '2026-09-05',
            'lines' => [['account_id' => $adverts, 'amount' => 99.99, 'tax_rate_id' => $this->std()], ['account_id' => $other, 'amount' => 50]]])->assertSuccessful()->json('id');
        $p = $this->getJson("/api/v1/finance/payments/$id")->json();
        $this->assertEquals([99.99, 50], array_column($p['lines'], 'amount'));
        $je = Payment::find($id)->journal_entry_id;
        $this->putJson("/api/v1/finance/payments/$id", ['method' => 'cash'] + collect($p)->only(['date', 'bank_account_id', 'contact_id', 'reference', 'memo', 'lines'])->all())->assertOk();
        $this->assertSame([$je, 'cash'], [Payment::find($id)->journal_entry_id, Payment::find($id)->method]);

        $p['lines'][1]['account_id'] = $adverts;
        $this->putJson("/api/v1/finance/payments/$id", ['lines' => $p['lines']])->assertOk();
        $this->assertEquals(0, app(Reports::class)->balance(Account::find($other)));
        $this->assertEquals(-149.99, $this->bal('sales', 'bank_main'));
        $this->balanced('sales');

        $this->putJson("/api/v1/finance/payments/$id", ['lines' => []])->assertUnprocessable();
        $this->putJson("/api/v1/finance/payments/$id", ['bank_account_id' => $adverts])->assertUnprocessable();
    }

    public function test_an_invoice_payment_keeps_its_invoice_and_updates_what_is_owed(): void
    {
        $docs = app(DocumentService::class);
        $inv = $docs->approve($docs->save(new Invoice, ['contact_id' => Contact::create(['name' => 'Seller', 'type' => 'customer'])->id, 'date' => '2026-09-01', 'due_date' => '2026-09-30',
            'lines' => [['account_id' => $this->acc('sales', 'commission_income'), 'description' => 'Commission', 'quantity' => 1, 'unit_price' => 1000]]], null), null);
        $id = $this->postJson('/api/v1/finance/payments', ['direction' => 'received', 'bank_account_id' => $this->acc('sales', 'bank_main'), 'date' => '2026-09-05',
            'allocations' => [['id' => $inv->id, 'amount' => 1000]]])->json('id');
        $this->assertSame('paid', $inv->fresh()->status);
        $d = $this->getJson("/api/v1/finance/payments/$id")->assertOk()->json();
        $this->assertEquals([1000, $inv->number], [$d['allocations'][0]['max'], $d['allocations'][0]['number']]);

        $this->putJson("/api/v1/finance/payments/$id", ['reference' => 'EFT 1', 'date' => '2026-09-06'])->assertOk();
        $this->assertSame('paid', $inv->fresh()->status);
        $this->putJson("/api/v1/finance/payments/$id", ['allocations' => [['id' => $inv->id, 'amount' => 400]]])->assertOk();
        $this->assertSame('partial', $inv->fresh()->status);
        $this->assertEquals(600, $inv->fresh()->balanceDue());
        $this->assertEquals([400, 600], [$this->bal('sales', 'bank_main'), $this->bal('sales', 'ar')]);
        $this->putJson("/api/v1/finance/payments/$id", ['allocations' => [['id' => $inv->id, 'amount' => 1000.01]]])->assertUnprocessable();
        $this->putJson("/api/v1/finance/payments/$id", ['allocations' => [['id' => $inv->id + 99, 'amount' => 100]]])->assertUnprocessable();
        $this->assertEquals(400, $this->bal('sales', 'bank_main'));
        $this->putJson("/api/v1/finance/payments/$id", ['allocations' => [['id' => $inv->id, 'amount' => 1000]]])->assertOk();
        $this->assertSame('paid', $inv->fresh()->status);
        $this->balanced('sales');
    }

    public function test_bank_matching_lock_date_void_and_roles(): void
    {
        $id = $this->receive('sales');
        $t = BankTransaction::create(['bank_account_id' => $this->acc('sales', 'bank_main'), 'date' => '2026-09-05', 'description' => 'X', 'amount' => 1150,
            'journal_entry_id' => Payment::find($id)->journal_entry_id, 'status' => 'matched']);
        $line = $this->getJson("/api/v1/finance/payments/$id")->json('lines.0');
        $this->putJson("/api/v1/finance/payments/$id", ['lines' => [['amount' => 5] + $line]])->assertUnprocessable()->assertJsonValidationErrors('amount');
        // Still matched to the same statement line after another kind of edit.
        $this->putJson("/api/v1/finance/payments/$id", ['date' => '2026-09-07', 'reference' => 'Fixed'])->assertOk();
        $this->assertSame(Payment::find($id)->journal_entry_id, $t->fresh()->journal_entry_id);
        $t->update(['status' => 'reconciled']);
        $this->putJson("/api/v1/finance/payments/$id", ['date' => '2026-09-08'])->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->putJson("/api/v1/finance/payments/$id", ['reference' => 'Still fine'])->assertOk();

        AccountingSetting::current()->update(['lock_date' => '2026-09-30']);
        $this->putJson("/api/v1/finance/payments/$id", ['reference' => 'Locked'])->assertUnprocessable();
        $this->assertSame('Still fine', Payment::find($id)->reference);
        AccountingSetting::current()->update(['lock_date' => null]);

        $this->postJson("/api/v1/finance/payments/$id/void")->assertOk();
        $this->putJson("/api/v1/finance/payments/$id", ['reference' => 'No'])->assertUnprocessable();
        $this->actingAs($this->makeUser('agent'));
        $this->putJson("/api/v1/finance/payments/$id", ['reference' => 'No'])->assertForbidden();
    }

    public function test_money_moved_by_the_rentals_module_keeps_its_amounts(): void
    {
        $this->actingAs($this->makeUser('admin'));
        $id = $this->postJson('/api/v1/rentals', ['property_address' => '9 Trust St', 'landlord_name' => 'L Owner', 'tenant_name' => 'T Renter', 'monthly_rent' => 10000,
            'management_fee_percent' => 10])->json('id');
        $this->postJson("/api/v1/rentals/$id/bill-rent", ['period' => now()->format('Y-m')])->assertOk();
        $inv = Book::run('trust', fn () => Invoice::latest('id')->first());
        $rent = $this->book('trust')->postJson('/api/v1/finance/payments', ['direction' => 'received', 'bank_account_id' => $this->acc('trust', 'bank_main'), 'date' => now()->toDateString(),
            'allocations' => [['id' => $inv->id, 'amount' => 10000]]])->json('id');
        $this->book('sales')->postJson("/api/v1/rentals/$id/pay-landlord", ['date' => now()->toDateString()])->assertOk();

        $trust = Book::run('trust', fn () => Payment::all());
        $this->assertCount(3, $trust); // rent in, fees out, landlord out
        foreach ($trust as $p) {
            $d = $this->book('trust')->getJson('/api/v1/finance/payments/'.$p->id)->assertOk()->json();
            $this->assertNotNull($d['locks']['money'], $p->number);
            $change = $p->id === $rent ? ['allocations' => [['id' => $inv->id, 'amount' => 1]]] : ['lines' => [['amount' => 1] + $d['lines'][0]]];
            $this->putJson('/api/v1/finance/payments/'.$p->id, $change)->assertUnprocessable()->assertJsonValidationErrors('amount');
            $this->putJson('/api/v1/finance/payments/'.$p->id, ['reference' => 'Bank ref 1', 'memo' => 'Reworded'])->assertOk();
            // Rewording doesn't lift the protection.
            $this->assertNotNull($this->getJson('/api/v1/finance/payments/'.$p->id)->json('locks.money'));
        }
        $fee = Book::run('rentals', fn () => Payment::sole());
        $this->assertNotNull($this->book('rentals')->getJson('/api/v1/finance/payments/'.$fee->id)->json('locks.money'));
        $o = $this->book('sales')->getJson('/api/v1/trust/overview')->json();
        $this->assertEquals([0, 0], [$o['difference'], $o['bank']]);
        $this->balanced('trust');
    }
}
