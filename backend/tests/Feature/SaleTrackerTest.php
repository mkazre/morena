<?php

namespace Tests\Feature;

use App\Models\Deal;
use App\Models\PipelineStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Buyers and sellers follow the sale on a private page: stages and dates, never prices or commission. */
class SaleTrackerTest extends TestCase
{
    use RefreshDatabase;

    public function test_private_progress_page(): void
    {
        $this->seedReference();
        $agent = $this->makeAgent(null, 'Selling Agent');
        $agent->user->update(['phone' => '082 333 4444']);
        $stages = PipelineStage::orderBy('position')->get();
        $deal = Deal::create(['property_title' => '7 Jacaranda Lane, Lynnwood', 'sale_value' => 3150000, 'pipeline_stage_id' => $stages[2]->id, 'selling_agent_id' => $agent->id,
            'buyer_name' => 'B Buyer', 'seller_name' => 'S Seller', 'status' => 'open', 'expected_close_date' => now()->addMonths(2)->toDateString()]);

        $this->actingAs($this->makeAgent(null, 'Someone Else')->user);
        $this->getJson('/api/v1/deals/'.$deal->id.'/track')->assertForbidden();

        $this->actingAs($agent->user);
        $url = $this->getJson('/api/v1/deals/'.$deal->id.'/track')->assertOk()->assertJsonPath('views', 0)->json('url');
        $this->app['auth']->forgetGuards();

        $page = $this->get(parse_url($url, PHP_URL_PATH))->assertOk()->assertSee('7 Jacaranda Lane, Lynnwood')->assertSee($stages[2]->name)
            ->assertSee('Where we are now')->assertSee('Selling Agent')->assertSee('tel:0823334444', false)->getContent();
        $this->assertStringNotContainsString('3150000', $page);
        $this->assertStringNotContainsString('3 150 000', $page);
        $this->assertSame(1, $deal->fresh()->track_views);

        // A new link retires the old one.
        $this->actingAs($agent->user);
        $new = $this->postJson('/api/v1/deals/'.$deal->id.'/track/reset')->assertOk()->json('url');
        $this->assertNotSame($url, $new);
        $this->get(parse_url($url, PHP_URL_PATH))->assertNotFound();
    }
}
