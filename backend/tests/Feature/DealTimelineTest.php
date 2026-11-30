<?php

namespace Tests\Feature;

use App\Models\Deal;
use App\Models\PipelineStage;
use App\Services\DealService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class DealTimelineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        $this->withHeader('Referer', 'http://localhost:8000/auth/Login.html');
    }

    private function sid(string $name): int
    {
        return PipelineStage::where('name', $name)->value('id');
    }

    public function test_back_date_a_deal_and_each_stage(): void
    {
        $agent = $this->makeAgent();
        $deal = app(DealService::class)->create(['property_title' => '5 History Ln', 'sale_value' => 2_000_000, 'selling_agent_id' => $agent->id], null);
        $this->actingAs($agent->user);
        $this->putJson("/api/v1/deals/{$deal->id}/timeline", ['stages' => [$this->sid('New application') => '2025-01-10']])->assertForbidden();

        $this->actingAs($this->makeUser('admin'));
        $this->putJson("/api/v1/deals/{$deal->id}/timeline", ['started_on' => '2025-01-05', 'stages' => [$this->sid('New application') => '2099-01-01']])->assertStatus(422); // future
        $r = $this->putJson("/api/v1/deals/{$deal->id}/timeline", ['started_on' => '2025-01-05', 'stages' => [
            $this->sid('New application') => '2025-01-05', $this->sid('Submitted to banks') => '2025-02-01', $this->sid('Loan amount approved') => '2025-03-15',
        ]])->assertOk()->json();
        $this->assertSame('2025-01-05', $r['started_on']);
        $this->assertSame('2025-03-15', $r['stage_dates'][$this->sid('Loan amount approved')]);
        $this->assertSame('Loan amount approved', $r['deal']['stage']);
        $this->assertSame('open', $r['deal']['status']);

        // Dating the final stage closes it on that date.
        $this->putJson("/api/v1/deals/{$deal->id}/timeline", ['stages' => [$this->sid('New application') => '2025-01-05', $this->sid('Registered') => '2025-06-30']])->assertOk();
        $d = $deal->fresh();
        $this->assertSame('closed', $d->status);
        $this->assertSame('2025-06-30', $d->closed_at->toDateString());
        $this->assertSame('2025-06-30', $d->registration_date->toDateString());
    }

    public function test_import_historical_deals_with_stage_dates(): void
    {
        $agent = $this->makeAgent(name: 'Naledi Import');
        $this->actingAs($this->makeUser('admin'));
        $tpl = $this->get('/api/v1/deals/import-template')->assertOk()->getContent();
        $this->assertStringContainsString('Loan amount approved', $tpl);

        $csv = "Property,Price,Commission %,Started,Seller,Seller ID,Buyer,Agent email,New application,Submitted to banks,Loan amount approved,Registered\n"
            ."\"9 Old Rd, Akasia\",\"R1,500,000\",7,2024-02-01,Venter Family Trust,IT 99/2001,Thabo M,{$agent->user->email},2024-02-01,2024-03-01,2024-04-10,2024-06-20\n"
            ."2 New St,900000,6,2025-08-01,,,,,2025-08-01,2025-09-01,,\n"
            .",,,,,,,,,,,\n";
        $r = $this->post('/api/v1/deals/import', ['file' => UploadedFile::fake()->createWithContent('deals.csv', $csv)], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertSame(2, $r['created']);
        $old = Deal::where('property_title', '9 Old Rd, Akasia')->first();
        $this->assertSame('closed', $old->status);
        $this->assertSame('2024-06-20', $old->closed_at->toDateString());
        $this->assertSame('2024-02-01', $old->created_at->toDateString());
        $this->assertSame('trust', $old->seller_type);
        $this->assertEquals(105000, $old->commission->commission_amount); // 7% of R1.5m
        $this->assertSame(4, $old->stageHistory()->count());
        $this->assertSame('Submitted to banks', Deal::where('property_title', '2 New St')->first()->stage->name);
    }
}
