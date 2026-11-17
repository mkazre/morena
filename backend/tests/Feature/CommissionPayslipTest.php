<?php

namespace Tests\Feature;

use App\Models\Accounting\Account;
use App\Models\CommissionPayslip;
use App\Services\Accounting\Reports;
use App\Services\DealService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommissionPayslipTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        $this->withHeader('Referer', 'http://localhost:8000/auth/Login.html');
    }

    public function test_deal_rate_parties_attorneys_and_id_search(): void
    {
        $agent = $this->makeAgent(name: 'Lerato Agent');
        $this->actingAs($agent->user);
        $deal = $this->postJson('/api/v1/deals', [
            'property_title' => '12 Oak Ave, Akasia', 'sale_value' => 2_000_000, 'commission_rate_percent' => 7.5,
            'seller_name' => 'Mokoena Family Trust', 'seller_type' => 'trust', 'seller_id_number' => 'IT 1234/2015',
            'buyer_name' => 'Sipho Dlamini', 'buyer_id_number' => '8001015009087', 'buyer_phone' => '082 555 0101',
        ])->assertCreated()->json('data');
        $this->putJson('/api/v1/deals/'.$deal['id'], ['transfer_attorney_firm' => 'Smit & Venter Inc', 'transfer_attorney_contact' => 'Anna Smit',
            'transfer_attorney_phone' => '012 345 6789', 'bond_attorney_firm' => 'Mahlangu Attorneys'])->assertOk();

        $show = $this->getJson('/api/v1/deals/'.$deal['id'])->assertOk()->json();
        $this->assertSame(7.5, $show['commission_rate_percent']);
        $this->assertNull($show['commission']['commission_amount']); // agents only see their own share
        $this->assertSame(150000.0, (float) $this->actingAs($this->makeUser('admin'))->getJson('/api/v1/deals/'.$deal['id'])->json('commission.commission_amount')); // 7.5% of R2m, not the 6% default
        $this->actingAs($agent->user);
        $this->assertSame('Smit & Venter Inc', $show['attorneys']['transfer']['firm']);
        $this->assertSame('Anna Smit', $show['attorneys']['transfer']['contact']);
        $this->assertSame('trust', $show['seller_type']);
        $this->assertSame('082 555 0101', $show['buyer_phone']);

        // Search by ID number, by trust registration, and by buyer name + surname.
        foreach (['8001015009087', 'IT 1234', 'Sipho Dlamini', 'Mokoena'] as $term) {
            $this->assertCount(1, $this->getJson('/api/v1/deals?search='.urlencode($term))->json('data'), $term);
        }
        $this->assertSame('Deals', $this->getJson('/api/v1/search?q=8001015009087')->json('data.0.group'));

        // The rate stays on the deal when the default changes; changes are logged.
        \App\Models\CommissionSetting::current()->update(['base_rate_percent' => 5]);
        $this->putJson('/api/v1/deals/'.$deal['id'], ['buyer_name' => 'Sipho Dlamini'])->assertOk();
        $this->assertEquals(7.5, $this->getJson('/api/v1/deals/'.$deal['id'])->json('commission_rate_percent'));
        $this->putJson('/api/v1/deals/'.$deal['id'], ['commission_rate_percent' => 6.5])->assertOk();
        $this->assertStringContainsString('7.5% to 6.5%', implode(' | ', array_column($this->getJson('/api/v1/deals/'.$deal['id'])->json('activity'), 'text')));
    }

    public function test_advance_then_balance_taxed_cumulatively_by_tax_table(): void
    {
        $agent = $this->makeAgent(name: 'Thabo Agent');
        $deals = app(DealService::class);
        // R10m at 6% = R600 000; junior tier 40% → R240 000 to the agent.
        $deal = $deals->create(['property_title' => '1 Big House', 'sale_value' => 10_000_000, 'commission_rate_percent' => 6, 'selling_agent_id' => $agent->id], null);
        $c = $deal->fresh()->commission;
        $this->assertSame(240000.0, $c->agent_share);

        $finance = $this->makeUser('finance');
        $finance->staff()->create(['role_title' => 'Accountant', 'department' => 'finance']);
        $this->actingAs($finance);
        $key = 'agent|'.$agent->id;
        $preview = $this->getJson("/api/v1/commissions/{$c->id}/payout?paid_on=2026-01-15")->assertOk()->json();
        $this->assertSame(240000.0, (float) $preview['recipients'][0]['outstanding']);

        // Advance before registration: R100 000 in month 11 of 2025/26 → annualised R109 090.91 → 18% − R17 235 rebate = R2 401.36/yr × 11/12.
        $this->postJson("/api/v1/commissions/{$c->id}/pay", ['kind' => 'advance', 'paid_on' => '2026-01-15', 'amounts' => [$key => 100000]])->assertOk();
        $adv = CommissionPayslip::first();
        $this->assertSame(2201.25, $adv->tax);
        $this->assertSame(97798.75, $adv->net);
        $this->assertSame('pending', $c->fresh()->status);

        // Can't overpay.
        $this->postJson("/api/v1/commissions/{$c->id}/pay", ['kind' => 'balance', 'paid_on' => '2026-02-20', 'amounts' => [$key => 150000]])->assertStatus(422);

        // Balance on registration: YTD R240 000 over 12 months → R42 678 + 26% × R2 900 − R17 235 = R26 197 due; less R2 201.25 already deducted.
        $this->postJson("/api/v1/commissions/{$c->id}/pay", ['kind' => 'balance', 'paid_on' => '2026-02-20', 'amounts' => [$key => 140000]])->assertOk();
        $bal = CommissionPayslip::latest('id')->first();
        $this->assertSame(23995.75, $bal->tax);
        $this->assertSame('CP-00002', $bal->number);
        $this->assertSame('paid', $c->fresh()->status);

        // Books: commission expense = gross; PAYE payable = tax withheld.
        $r = app(Reports::class);
        $this->assertSame(240000.0, $r->balance(Account::system('agent_commission')));
        $this->assertSame(26197.0, $r->balance(Account::system('paye_payable')));

        // The agent sees their payslips (and only theirs).
        $this->actingAs($agent->user);
        $mine = $this->getJson('/api/v1/my-payslips')->assertOk()->json();
        $this->assertCount(2, $mine['data']);
        $slip = $this->getJson('/api/v1/payslips/commission/'.$bal->id)->assertOk()->json();
        $this->assertEquals(100000, $slip['deal']['paid_before']);
        $this->assertSame(12, $slip['workings']['months_into_tax_year']);
        $other = $this->makeAgent(name: 'Other Agent');
        $this->actingAs($other->user);
        $this->getJson('/api/v1/payslips/commission/'.$bal->id)->assertNotFound();
        $this->assertCount(0, $this->getJson('/api/v1/my-payslips')->json('data'));
        $this->postJson("/api/v1/commissions/{$c->id}/pay", ['kind' => 'full', 'paid_on' => '2026-02-20', 'amounts' => []])->assertForbidden();
    }

    public function test_payment_in_2026_27_uses_the_new_sars_table(): void
    {
        $agent = $this->makeAgent();
        // R50 000 in October 2026 = month 8 of 2026/27 → R75 000 a year → 18% = R13 500, less the R17 820 rebate = no tax.
        $small = app(\App\Services\CommissionPayouts::class)->tax($agent, 50000, '2026-10-15');
        $this->assertSame('2026/27', $small['tax_year']);
        $this->assertSame(0.0, $small['tax']);
        // R240 000 in month 8 → R360 000 a year → R44 118 + 26% × R114 900 − R17 820 = R56 172 a year; × 8/12 = R37 448.
        $this->assertSame(37448.0, app(\App\Services\CommissionPayouts::class)->tax($agent, 240000, '2026-10-15')['tax']);
    }

    public function test_fixed_rate_directive_and_tax_settings(): void
    {
        $agent = $this->makeAgent(name: 'Zanele Agent');
        $deal = app(DealService::class)->create(['property_title' => '3 Small Flat', 'sale_value' => 1_000_000, 'commission_rate_percent' => 5, 'selling_agent_id' => $agent->id], null);
        $this->actingAs($this->makeUser('admin'));
        $this->putJson("/api/v1/staff/{$agent->id}/commission-tax", ['commission_tax_method' => 'fixed'])->assertStatus(422); // % required
        $this->putJson("/api/v1/staff/{$agent->id}/commission-tax", ['commission_tax_method' => 'fixed', 'commission_tax_percent' => 18.5,
            'bank_name' => 'FNB', 'bank_account_number' => '62000012345'])->assertOk();
        $this->assertNotSame('62000012345', \DB::table('staff')->where('id', $agent->id)->value('bank_account_number')); // encrypted at rest

        $c = $deal->fresh()->commission; // 5% of R1m = R50 000; 40% = R20 000
        $this->postJson("/api/v1/commissions/{$c->id}/pay", ['kind' => 'full', 'paid_on' => now()->toDateString(), 'amounts' => ['agent|'.$agent->id => 20000]])->assertOk();
        $p = CommissionPayslip::first();
        $this->assertSame(3700.0, $p->tax);
        $this->assertSame(16300.0, $p->net);
        $this->assertSame('••••2345', $this->getJson('/api/v1/payslips/commission/'.$p->id)->json('employee.account'));
    }
}
