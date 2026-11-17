<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\Commission;
use App\Models\Deal;
use App\Models\Document;
use App\Models\StaffDocumentType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StaffDocumentsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        Storage::fake('local');
        config(['filesystems.default' => 'local']);
    }

    public function test_hr_tracks_required_documents_and_staff_upload_their_own(): void
    {
        Mail::fake();
        $agent = $this->makeAgent(name: 'Thandi Mokoena');
        $hr = $this->makeUser('hr');
        $ffc = StaffDocumentType::where('name', 'FFC certificate')->sole();
        $contract = StaffDocumentType::where('name', 'Signed contract')->sole();
        $termination = StaffDocumentType::where('name', 'Termination letter')->sole();

        $this->actingAs($hr);
        $row = collect($this->getJson('/api/v1/staff-documents')->assertOk()->json('staff'))->firstWhere('staff_id', $agent->id);
        $items = collect($row['checklist']['items'])->keyBy('name');
        $this->assertSame('missing', $items['ID document']['status']);
        $this->assertSame('missing', $items['FFC certificate']['status'], 'agents need an FFC');
        $this->assertSame('na', $items['Termination letter']['status'], 'only once someone leaves');
        $this->assertSame(5, $row['checklist']['needed']);

        // HR uploads the signed contract, then replaces it (new version, same document).
        $this->post('/api/v1/staff-documents/'.$agent->id.'/'.$contract->id, ['file' => UploadedFile::fake()->create('contract.pdf', 50, 'application/pdf')], ['Accept' => 'application/json'])->assertOk();
        $this->post('/api/v1/staff-documents/'.$agent->id.'/'.$contract->id, ['file' => UploadedFile::fake()->create('contract-v2.pdf', 50, 'application/pdf')], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('checklist.items.3.status', 'ok')->assertJsonPath('checklist.items.3.document.version', 2);
        $this->assertSame(1, Document::where('staff_document_type_id', $contract->id)->count());

        // FFC needs an expiry date; one expiring soon is flagged.
        $this->post('/api/v1/staff-documents/'.$agent->id.'/'.$ffc->id, ['file' => UploadedFile::fake()->create('ffc.pdf', 20, 'application/pdf')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->post('/api/v1/staff-documents/'.$agent->id.'/'.$ffc->id, ['file' => UploadedFile::fake()->create('ffc.pdf', 20, 'application/pdf'), 'expires_on' => now()->addDays(10)->toDateString()], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('checklist.items.2.status', 'expiring');

        // Remind: bell + email.
        $this->postJson('/api/v1/staff-documents/'.$agent->id.'/remind')->assertOk()->assertJsonPath('sent_to', $agent->user->email);
        $this->assertDatabaseHas('email_log', ['to' => $agent->user->email]);

        // HR adds a requirement; it shows for everyone.
        $type = $this->postJson('/api/v1/staff-document-types', ['name' => 'Proof of address', 'applies_to' => 'everyone', 'stage' => 'joining', 'required' => true])->assertOk()->json();
        $this->assertCount(7, $this->getJson('/api/v1/staff-documents')->json('types'));

        // The agent sees their own list, uploads what they're allowed to, and HR is notified.
        $this->actingAs($agent->user);
        $this->getJson('/api/v1/staff-documents')->assertForbidden();
        $this->getJson('/api/v1/my-staff-documents')->assertOk()->assertJsonPath('checklist.done', 2);
        $this->post('/api/v1/my-staff-documents/'.$contract->id, ['file' => UploadedFile::fake()->create('x.pdf', 5, 'application/pdf')], ['Accept' => 'application/json'])->assertForbidden();
        $this->post('/api/v1/my-staff-documents/'.$type['id'], ['file' => UploadedFile::fake()->image('address.jpg')], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('checklist.done', 3);
        $this->assertTrue(AppNotification::where('user_id', $hr->id)->where('type', 'staff_document')->exists());
        // They can open their own documents.
        $doc = Document::where('staff_document_type_id', $type['id'])->sole();
        $this->get('/api/v1/documents/'.$doc->id.'/download')->assertOk();

        // Once someone leaves, the termination letter is needed.
        $agent->update(['status' => 'terminated']);
        $this->actingAs($hr);
        $this->getJson('/api/v1/staff-documents/'.$agent->id)->assertOk()->assertJsonPath('checklist.items.5.status', 'missing');
        $this->assertSame($termination->id, $this->getJson('/api/v1/staff-documents/'.$agent->id)->json('checklist.items.5.type_id'));
    }

    public function test_profile_pictures(): void
    {
        $agent = $this->makeAgent(name: 'Thandi Mokoena');
        $this->actingAs($agent->user);
        $url = $this->post('/api/v1/me/photo', ['photo' => UploadedFile::fake()->image('me.png', 1200, 1200)], ['Accept' => 'application/json'])->assertOk()->json('photo_url');
        $this->assertNotNull($url);
        $this->getJson('/api/v1/auth/me')->assertJsonPath('user.photo_url', $url);
        $this->get('/api/v1/users/'.$agent->user_id.'/photo')->assertOk();
        // The business card uses the same picture.
        $this->assertTrue($this->getJson('/api/v1/cards/me')->json('completeness.items.0.done') ?? true);
        $this->assertNotNull($this->getJson('/api/v1/cards/me')->json('resolved.photo_url'));

        // HR sets someone else's; agents can't.
        $other = $this->makeAgent(name: 'Sipho Khumalo');
        $this->post('/api/v1/staff/'.$other->id.'/photo', ['photo' => UploadedFile::fake()->image('x.png')], ['Accept' => 'application/json'])->assertForbidden();
        $this->actingAs($this->makeUser('hr'));
        $this->post('/api/v1/staff/'.$other->id.'/photo', ['photo' => UploadedFile::fake()->image('x.png')], ['Accept' => 'application/json'])->assertOk();
        $this->assertNotNull($this->getJson('/api/v1/staff/'.$other->id)->json('staff.photo_url'));

        $this->actingAs($agent->user);
        $this->deleteJson('/api/v1/me/photo')->assertOk();
        $this->assertNull($agent->user->fresh()->photo_path);
    }

    public function test_agents_only_see_their_own_commission(): void
    {
        $a = $this->makeAgent(name: 'Agent One');
        $b = $this->makeAgent(name: 'Agent Two');
        $deal = Deal::create(['property_title' => '12 Oak Street', 'sale_value' => 2000000, 'selling_agent_id' => $b->id, 'listing_agent_id' => $a->id,
            'pipeline_stage_id' => \App\Models\PipelineStage::ordered()->first()->id, 'status' => 'open']);
        $other = Deal::create(['property_title' => '9 Elm Road', 'sale_value' => 1500000, 'selling_agent_id' => $b->id, 'listing_agent_id' => $b->id,
            'pipeline_stage_id' => \App\Models\PipelineStage::ordered()->first()->id, 'status' => 'open']);
        Commission::create(['deal_id' => $deal->id, 'agent_id' => $a->id, 'co_agent_id' => $b->id, 'sale_value' => 2000000, 'commission_amount' => 100000, 'vat_amount' => 15000,
            'agent_share' => 30000, 'co_agent_share' => 20000, 'agency_share' => 50000, 'referral_fee_amount' => 0, 'status' => 'pending']);

        $this->actingAs($a->user);
        $ids = collect($this->getJson('/api/v1/deals')->assertOk()->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($deal->id));
        $this->assertFalse($ids->contains($other->id), 'agents only see their own deals');
        $this->assertSame([$deal->id], $ids->all());
        $this->getJson('/api/v1/deals/'.$other->id)->assertNotFound();

        $c = $this->getJson('/api/v1/deals/'.$deal->id)->assertOk()->json('commission');
        $this->assertTrue($c['mine_only']);
        $this->assertEquals(30000, $c['my_share']);
        $this->assertNull($c['commission_amount']);
        $this->assertNull($c['agency_share']);
        $this->assertArrayNotHasKey('co_agent_share', $c);
        $this->assertNull($this->getJson('/api/v1/deals')->json('data.0.commission'));

        $row = $this->getJson('/api/v1/commissions')->assertOk()->json('data.0');
        $this->assertEquals(30000, $row['my_share']);
        $this->assertNull($row['agency_share']);
        $this->assertNull($row['co_agent_share']);
        $this->assertNull($row['gross_amount']);

        // The co-agent sees only their part.
        $this->actingAs($b->user);
        $this->assertEquals(20000, $this->getJson('/api/v1/deals/'.$deal->id)->json('commission.my_share'));
        $this->assertNull($this->getJson('/api/v1/commissions')->json('data.0.agent_share'));

        // Admin still sees the full breakdown.
        $this->actingAs($this->makeUser('admin'));
        $full = $this->getJson('/api/v1/deals/'.$deal->id)->json('commission');
        $this->assertArrayNotHasKey('mine_only', $full);
        $this->assertEquals(50000, $full['agency_share']);
    }
}
