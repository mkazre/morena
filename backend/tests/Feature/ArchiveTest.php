<?php

namespace Tests\Feature;

use App\Models\Accounting\Account;
use App\Models\Accounting\Invoice;
use App\Models\Accounting\JournalEntry;
use App\Models\Commission;
use App\Models\CommissionPayslip;
use App\Models\Deal;
use App\Models\Task;
use App\Services\Accounting\Reports;
use App\Services\DealService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ArchiveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        $this->withHeader('Referer', 'http://localhost:8000/auth/Login.html');
        config(['mail.default' => 'array']);
    }

    /** A closed deal with a commission invoice, a paid commission payslip, a task, notes and a stage history. */
    private function busyDeal(): Deal
    {
        $agent = $this->makeAgent();
        $agent->update(['commission_tax_method' => 'fixed', 'commission_tax_percent' => 25]);
        $deals = app(DealService::class);
        $deal = $deals->create(['property_title' => '7 Archive Rd', 'sale_value' => 1_000_000, 'seller_name' => 'J Seller', 'buyer_name' => 'B Buyer', 'selling_agent_id' => $agent->id], null);
        while ($deal->fresh()->status !== 'closed') {
            $deals->advance($deal->fresh(), null);
        }
        Task::create(['title' => 'Chase transfer', 'assigned_to' => $agent->user_id, 'related_type' => Deal::class, 'related_id' => $deal->id, 'status' => 'open']);
        DB::table('deal_comments')->insert(['deal_id' => $deal->id, 'user_id' => $agent->user_id, 'body' => 'Bond approved', 'created_at' => now(), 'updated_at' => now()]);
        app(\App\Services\CommissionPayouts::class)->pay($deal->fresh()->commission, 'full', now()->toDateString(), null, null, null);

        return $deal->fresh();
    }

    public function test_deleting_a_deal_archives_everything_and_restore_brings_it_back(): void
    {
        $deal = $this->busyDeal();
        $r = app(Reports::class);
        $tb = fn () => [$r->trialBalance(now()->toDateString())['total_debit'], $r->balance(Account::system('commission_income'))];
        $before = $tb();
        $this->assertNotEquals(0.0, $before[1]);
        $counts = fn () => [Deal::count(), Commission::count(), CommissionPayslip::count(), Invoice::where('deal_id', $deal->id)->count(), Task::where('related_id', $deal->id)->count(),
            DB::table('deal_stage_history')->where('deal_id', $deal->id)->count(), DB::table('deal_comments')->where('deal_id', $deal->id)->count(), JournalEntry::count()];
        $full = $counts();

        // Agents can't; admins must give a reason.
        $this->actingAs($deal->sellingAgent->user);
        $this->postJson('/api/v1/archive/delete', ['type' => 'deal', 'ids' => [$deal->id], 'reason' => 'x'])->assertForbidden();
        $admin = $this->makeUser('admin');
        $this->actingAs($admin);
        $this->postJson('/api/v1/archive/delete', ['type' => 'deal', 'ids' => [$deal->id]])->assertStatus(422);

        $p = $this->postJson('/api/v1/archive/preview', ['type' => 'deal', 'ids' => [$deal->id]])->assertOk()->json();
        $tables = array_column($p['tables'], 'count', 'table');
        $this->assertSame(1, $tables['deals']);
        foreach (['commissions', 'commission_payslips', 'invoices', 'tasks', 'deal_stage_history', 'deal_comments', 'journal_entries'] as $t) {
            $this->assertArrayHasKey($t, $tables, $t);
        }
        $this->assertNotEmpty($p['warnings']);
        $this->assertSame(1, Deal::count()); // preview changes nothing

        $batch = $this->postJson('/api/v1/archive/delete', ['type' => 'deal', 'ids' => [$deal->id], 'reason' => 'Demo data'])->assertOk()->json();
        $this->assertSame([0, 0, 0, 0, 0, 0, 0], array_slice($counts(), 0, 7));
        $this->assertSame(0.0, $r->balance(Account::system('commission_income'))); // out of the books
        $this->assertSame('Demo data', $this->getJson('/api/v1/archive')->json('data.0.reason'));

        $this->postJson('/api/v1/archive/'.$batch['id'].'/restore')->assertOk();
        $this->assertSame($full, $counts());
        $this->assertSame($before, $tb()); // books exactly as before
        $this->assertSame('7 Archive Rd', Deal::find($deal->id)->property_title);
        $this->postJson('/api/v1/archive/'.$batch['id'].'/restore')->assertStatus(422); // only once
    }

    public function test_finance_reset_needs_delete_and_emailed_code_and_is_restorable(): void
    {
        Mail::fake();
        $this->busyDeal();
        $admin = $this->makeUser('admin');
        $this->actingAs($admin);
        $journals = JournalEntry::count();
        $this->assertGreaterThan(0, $journals);
        $req = ['kind' => 'finance_reset', 'targets' => ['invoices', 'journal_entries', 'commission_payslips'], 'reason' => 'Clear test data'];

        $this->postJson('/api/v1/archive/bulk-preview', $req)->assertOk()->assertJsonPath('kind', 'finance_reset');
        $this->postJson('/api/v1/archive/bulk', $req + ['confirm' => 'DELETE', 'code' => '123456'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->postJson('/api/v1/archive/code', ['purpose' => 'finance_reset'])->assertOk();
        $code = DB::table('deletion_codes')->latest('id')->first();
        $this->assertNotNull($code);
        // We can't read the hashed code back, so capture it from the email body.
        $plain = null;
        $plain = preg_replace('/\D/', '', \App\Models\EmailLog::latest('id')->value('subject'));
        $this->postJson('/api/v1/archive/bulk', $req + ['confirm' => 'delete', 'code' => $plain])->assertStatus(422)->assertJsonValidationErrors('confirm');
        $batch = $this->postJson('/api/v1/archive/bulk', $req + ['confirm' => 'DELETE', 'code' => $plain])->assertOk()->json();
        $this->assertSame(0, JournalEntry::count());
        $this->assertSame(0, Invoice::count());
        $this->postJson('/api/v1/archive/bulk', $req + ['confirm' => 'DELETE', 'code' => $plain])->assertStatus(422); // code used once

        $this->postJson('/api/v1/archive/'.$batch['id'].'/restore')->assertOk();
        $this->assertSame($journals, JournalEntry::count());
        $tb = app(Reports::class)->trialBalance(now()->toDateString());
        $this->assertSame($tb['total_debit'], $tb['total_credit']);
    }

    public function test_deleting_staff_removes_login_and_restores_it(): void
    {
        $agent = $this->makeAgent(name: 'Gone Agent');
        $admin = $this->makeUser('admin');
        $this->actingAs($admin);
        $staffId = $agent->id;
        $userId = $agent->user_id;
        $b = $this->postJson('/api/v1/archive/delete', ['type' => 'staff', 'ids' => [$staffId], 'reason' => 'Duplicate profile'])->assertOk()->json();
        $this->assertNull(\App\Models\User::find($userId));
        $this->assertNull(\App\Models\Staff::find($staffId));
        $this->postJson('/api/v1/archive/'.$b['id'].'/restore')->assertOk();
        $this->assertSame('Gone Agent', \App\Models\User::find($userId)->name);
        $this->assertTrue(\App\Models\User::find($userId)->hasRole('agent'));
        $this->postJson('/api/v1/archive/delete', ['type' => 'staff', 'ids' => [\App\Models\Staff::where('user_id', $admin->id)->value('id') ?? 0], 'reason' => 'x'])->assertStatus(404);
    }
}
