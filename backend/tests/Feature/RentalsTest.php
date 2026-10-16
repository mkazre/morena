<?php

namespace Tests\Feature;

use App\Models\Accounting\Account;
use App\Models\Accounting\Invoice;
use App\Models\Rental;
use App\Models\RentalStage;
use App\Services\Accounting\Reports;
use App\Support\Book;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RentalsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        $this->withHeader('Referer', 'http://localhost:8000/auth/Login.html');
    }

    private function tb(string $book): array
    {
        return Book::run($book, fn () => app(Reports::class)->trialBalance(now()->toDateString()));
    }

    private function account(string $book, string $key): int
    {
        return Book::run($book, fn () => Account::system($key)->id);
    }

    public function test_the_three_sets_of_books_are_separate(): void
    {
        $this->actingAs($this->makeUser('admin'));
        foreach (['rentals', 'trust'] as $b) {
            $this->withHeader('X-Book', $b)->getJson('/api/v1/finance/accounts')->assertOk();
        }
        $this->assertSame(1, Account::withoutGlobalScope('book')->where('code', '1000')->where('book', 'rentals')->count());
        $this->assertSame(1, Account::withoutGlobalScope('book')->where('code', '1000')->where('book', 'trust')->count());

        // A rentals-book invoice is invisible from the sales books, and can't use a sales account.
        $contact = Book::run('rentals', fn () => \App\Models\Accounting\Contact::create(['name' => 'Landlord L', 'type' => 'customer'])->id);
        $line = ['description' => 'Letting fee', 'quantity' => 1, 'unit_price' => 1000, 'account_id' => $this->account('rentals', 'commission_income')];
        $inv = $this->withHeader('X-Book', 'rentals')->postJson('/api/v1/finance/invoices', ['contact_id' => $contact, 'date' => now()->toDateString(), 'due_date' => now()->toDateString(), 'lines' => [$line]])->assertSuccessful()->json();
        $this->assertStringStartsWith('RINV-', $inv['number']);
        $this->withHeader('X-Book', 'rentals')->postJson('/api/v1/finance/invoices/'.$inv['id'].'/approve')->assertOk();

        $this->withHeader('X-Book', 'sales')->getJson('/api/v1/finance/invoices/'.$inv['id'])->assertNotFound();
        $this->assertNotContains($inv['id'], collect($this->withHeader('X-Book', 'sales')->getJson('/api/v1/finance/invoices')->json('data'))->pluck('id'));
        $this->withHeader('X-Book', 'rentals')->postJson('/api/v1/finance/invoices', ['contact_id' => $contact, 'date' => now()->toDateString(), 'due_date' => now()->toDateString(),
            'lines' => [[...$line, 'account_id' => $this->account('sales', 'commission_income')]]])->assertUnprocessable();

        $this->assertSame([], $this->tb('sales')['rows']->all());
        $this->assertEquals(1000, collect($this->tb('rentals')['rows'])->firstWhere('code', '4000')['credit']);
        $this->assertSame([], $this->tb('trust')['rows']->all());
    }

    public function test_rentals_pipeline_with_stage_dates(): void
    {
        $this->actingAs($this->makeUser('admin'));
        $this->assertSame(count(RentalStage::DEFAULTS), RentalStage::count());
        $r = $this->postJson('/api/v1/rentals', ['property_address' => '5 Oak Ave', 'landlord_name' => 'L Owner', 'tenant_name' => 'T Renter', 'monthly_rent' => 9000])->assertOk()->json();
        $this->assertSame('open', $r['status']);
        $this->assertStringStartsWith('RNT-', $r['reference']);

        $active = RentalStage::where('effect', 'active')->first();
        $this->postJson('/api/v1/rentals/'.$r['id'].'/move', ['rental_stage_id' => $active->id])->assertOk()->assertJsonPath('status', 'active');

        $stages = RentalStage::ordered()->get();
        $dates = [$stages[0]->id => '2025-01-05', $stages[2]->id => '2025-01-20', $stages[5]->id => '2025-02-01'];
        $out = $this->putJson('/api/v1/rentals/'.$r['id'].'/timeline', ['started_on' => '2025-01-02', 'stages' => $dates])->assertOk()->json();
        $this->assertSame('open', $out['status']);
        $this->assertSame($stages[5]->id, $out['stage_id']);
        $this->assertSame('2025-01-20', collect($out['stages'])->firstWhere('id', $stages[2]->id)['reached_on']);
        $this->assertSame('2025-01-02', $out['started_on']);

        // Sales deals never see rentals.
        $this->assertSame(0, \App\Models\Deal::count());
    }

    public function test_trust_account_rent_deposit_payout_interest_and_refund_stay_balanced(): void
    {
        $this->actingAs($this->makeUser('admin'));
        $r = $this->postJson('/api/v1/rentals', ['property_address' => '9 Trust St', 'landlord_name' => 'L Owner', 'tenant_name' => 'T Renter',
            'monthly_rent' => 10000, 'deposit' => 10000, 'management_fee_percent' => 10, 'letting_fee_type' => 'months', 'letting_fee_value' => 0.5,
            'lease_start' => now()->startOfMonth()->toDateString(), 'lease_end' => now()->startOfMonth()->addYear()->subDay()->toDateString()])->assertOk()->json();
        $id = $r['id'];
        $this->postJson("/api/v1/rentals/$id/bill-deposit")->assertOk();
        $this->postJson("/api/v1/rentals/$id/bill-rent", ['period' => now()->format('Y-m')])->assertOk();
        $this->postJson("/api/v1/rentals/$id/bill-rent", ['period' => now()->format('Y-m')])->assertUnprocessable(); // once per month

        // The tenant pays both trust invoices.
        $rental = Rental::find($id);
        $invoices = Book::run('trust', fn () => Invoice::where('contact_id', $rental->tenant_contact_id)->get());
        $this->assertCount(2, $invoices);
        $this->assertTrue($invoices->every(fn ($i) => str_starts_with($i->number, 'TINV-')));
        $this->withHeader('X-Book', 'trust')->postJson('/api/v1/finance/payments', ['direction' => 'received', 'bank_account_id' => $this->account('trust', 'bank_main'),
            'date' => now()->toDateString(), 'allocations' => $invoices->map(fn ($i) => ['type' => 'invoice', 'id' => $i->id, 'amount' => $i->total])->all()])->assertSuccessful();

        $money = $this->withHeader('X-Book', 'sales')->getJson("/api/v1/rentals/$id")->json('trust');
        $this->assertEquals(10000, $money['landlord_balance']);
        $this->assertEquals(10000, $money['deposit_held']);
        $this->assertEquals(6900, $money['fees_due']['total']); // (1 000 management + 5 000 letting) + 15% VAT

        $out = $this->postJson("/api/v1/rentals/$id/pay-landlord", ['date' => now()->toDateString()])->assertOk()->json('result');
        $this->assertEquals(6900, $out['fees']);
        $this->assertEquals(3100, $out['paid']);

        // Trust: bank = deposit held; balanced.
        $o = $this->getJson('/api/v1/trust/overview')->assertOk()->json();
        $this->assertEquals(10000, $o['bank']);
        $this->assertEquals(0, $o['difference']);
        $this->assertEquals(0, $o['totals']['landlords']);
        // Rentals agency books: R6 000 fee income + R900 VAT, R6 900 in the bank.
        $tb = collect($this->tb('rentals')['rows']);
        $this->assertEquals(6900, $tb->firstWhere('code', '1000')['debit']);
        $this->assertEquals(1000, $tb->firstWhere('code', '4010')['credit']);
        $this->assertEquals(5000, $tb->firstWhere('code', '4000')['credit']);
        $this->assertEquals(900, $tb->firstWhere('code', '2200')['credit']);
        // Nothing in the sales books.
        $this->assertSame([], $this->tb('sales')['rows']->all());

        // Deposit interest, then refund with R500 deductions for the landlord.
        $this->postJson('/api/v1/trust/interest', ['date' => now()->toDateString(), 'amount' => 100])->assertOk();
        $refund = $this->postJson("/api/v1/rentals/$id/refund-deposit", ['date' => now()->toDateString(), 'deductions' => 500, 'note' => 'Wall repairs'])->assertOk()->json('result');
        $this->assertEquals(9600, $refund['refund']);
        $o = $this->getJson('/api/v1/trust/overview')->json();
        $this->assertEquals(0, $o['difference']);
        $this->assertEquals(500, $o['totals']['landlords']);
        $this->assertEquals(0, $o['totals']['deposits']);
        $tbt = $this->tb('trust');
        $this->assertEquals($tbt['total_debit'], $tbt['total_credit']);

        // A rental with trust money can't be deleted.
        $this->deleteJson("/api/v1/rentals/$id")->assertUnprocessable();
    }

    public function test_a_large_letting_fee_is_recovered_from_rent_over_several_payouts(): void
    {
        $this->actingAs($this->makeUser('admin'));
        $id = $this->postJson('/api/v1/rentals', ['property_address' => '3 Fee Rd', 'landlord_name' => 'L', 'tenant_name' => 'T', 'monthly_rent' => 10000,
            'management_fee_percent' => 10, 'letting_fee_type' => 'amount', 'letting_fee_value' => 12000])->json('id');
        $bank = $this->account('trust', 'bank_main');
        $payMonth = function (string $period) use ($id, $bank) {
            $this->postJson("/api/v1/rentals/$id/bill-rent", ['period' => $period])->assertOk();
            $inv = Book::run('trust', fn () => Invoice::latest('id')->first());
            $this->withHeader('X-Book', 'trust')->postJson('/api/v1/finance/payments', ['direction' => 'received', 'bank_account_id' => $bank, 'date' => now()->toDateString(),
                'allocations' => [['type' => 'invoice', 'id' => $inv->id, 'amount' => $inv->total]]])->assertSuccessful();
            $this->withHeader('X-Book', 'sales');

            return $this->postJson("/api/v1/rentals/$id/pay-landlord", ['date' => now()->toDateString()])->assertOk()->json();
        };

        // Month 1: R10 000 in — management R1 000 + as much letting fee as fits (all incl. VAT), landlord gets ~nothing.
        $m1 = $payMonth(now()->subMonth()->format('Y-m'));
        $this->assertEqualsWithDelta(10000, $m1['result']['fees'] + $m1['result']['paid'], 0.01);
        $this->assertGreaterThan(0, $m1['trust']['fees_due']['letting'] + Rental::find($id)->letting_fee_taken);
        // Month 2: the rest of the letting fee, then the landlord is paid the balance.
        $m2 = $payMonth(now()->format('Y-m'));
        $r = Rental::find($id);
        $this->assertTrue($r->letting_fee_charged);
        $this->assertEqualsWithDelta(12000, $r->letting_fee_taken, 0.01);
        $this->assertEqualsWithDelta(20000 - (2000 + 12000) * 1.15, $m1['result']['paid'] + $m2['result']['paid'], 0.02);
        $this->assertEquals(0, $this->getJson('/api/v1/trust/overview')->json('difference'));
    }

    public function test_agents_only_see_their_own_rentals_and_cannot_touch_trust_money(): void
    {
        $a = $this->makeAgent(null, 'A');
        $b = $this->makeAgent(null, 'B');
        $this->actingAs($a->user);
        $mine = $this->postJson('/api/v1/rentals', ['property_address' => 'Mine'])->assertOk()->json('id');
        $this->actingAs($b->user);
        $this->getJson("/api/v1/rentals/$mine")->assertNotFound();
        $this->assertCount(0, $this->getJson('/api/v1/rentals')->json('data'));
        $this->postJson("/api/v1/rentals/$mine/bill-rent", ['period' => now()->format('Y-m')])->assertForbidden();
        $this->actingAs($a->user);
        $this->assertNull($this->getJson("/api/v1/rentals/$mine")->json('trust'));
    }
}
