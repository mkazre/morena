<?php

namespace Tests\Feature;

use App\Models\AgentCard;
use App\Models\AppNotification;
use App\Models\Lead;
use App\Models\Listing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AgentCardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        Storage::fake('local');
        config(['filesystems.default' => 'local']);
        $this->withHeader('Referer', 'http://localhost:8000/auth/Login.html');
    }

    private function token(int $secondsAgo = 10): string
    {
        return Crypt::encryptString((string) (time() - $secondsAgo));
    }

    public function test_agent_builds_their_card_and_the_public_page_shows_it(): void
    {
        $staff = $this->makeAgent(name: 'Thandi Mokoena');
        $this->actingAs($staff->user);

        $me = $this->getJson('/api/v1/cards/me')->assertOk()->json();
        $this->assertSame('thandi-mokoena', $me['card']['slug']);
        $this->assertTrue($me['card']['published']);
        $this->assertTrue($me['live']);
        $this->assertSame('classic', $me['card']['theme']);
        $this->assertSame('Sales Agent', $me['resolved']['job_title']); // falls back to the staff record

        $this->putJson('/api/v1/cards/me', [
            'job_title' => 'Principal Property Practitioner', 'headline' => 'Helping families find home in Fourways',
            'bio' => "Fifteen years selling homes.\nFluent in Zulu.", 'phone' => '082 123 4567', 'socials' => ['linkedin' => 'linkedin.com/in/thandi'],
            'areas' => ['Fourways', ' Lonehill ', ''], 'languages' => ['English', 'isiZulu'], 'theme' => 'midnight', 'accent' => '#C9A45C',
            'testimonials' => [['name' => 'Sipho', 'text' => 'Sold in 3 weeks!', 'rating' => 5], ['name' => 'Empty', 'text' => '']],
            'video_url' => 'https://youtu.be/dQw4w9WgXcQ',
        ])->assertOk()->assertJsonPath('card.areas', ['Fourways', 'Lonehill'])
            ->assertJsonPath('card.socials.linkedin', 'https://linkedin.com/in/thandi')
            ->assertJsonPath('card.accent', '#c9a45c')
            ->assertJsonCount(1, 'card.testimonials');

        $this->post('/api/v1/cards/me/photo', ['photo' => UploadedFile::fake()->image('me.png', 1600, 1200)], ['Accept' => 'application/json'])->assertOk();
        $card = AgentCard::first();
        $this->assertStringEndsWith('.jpg', $card->photo_path);
        [$w] = getimagesizefromstring(Storage::get($card->photo_path));
        $this->assertSame(800, $w);

        Listing::create(['title' => 'Family home with pool', 'suburb' => 'Fourways', 'price' => 2450000, 'agent_id' => $staff->id, 'beds' => 4, 'baths' => 2]);

        $this->app['auth']->forgetGuards();
        $page = $this->get('/card/thandi-mokoena')->assertOk();
        $page->assertSee('Thandi Mokoena')->assertSee('Principal Property Practitioner')->assertSee('Family home with pool')
            ->assertSee('R 2 450 000')->assertSee('Sold in 3 weeks!')->assertSee('wa.me/27821234567', false)
            ->assertSee('youtube-nocookie.com/embed/dQw4w9WgXcQ', false)->assertSee('og:image', false);
        $this->assertSame(1, (int) \DB::table('agent_card_stats')->where('event', 'view')->sum('count'));
        $this->get('/card/thandi-mokoena?preview=1')->assertOk();
        $this->assertSame(1, (int) \DB::table('agent_card_stats')->where('event', 'view')->sum('count'), 'previews are not counted');

        $this->get('/card/thandi-mokoena/photo')->assertOk();

        $vcf = $this->get('/card/thandi-mokoena/contact.vcf')->assertOk();
        $this->assertStringContainsString('text/vcard', $vcf->headers->get('Content-Type'));
        $body = str_replace("\r\n ", '', $vcf->getContent()); // unfold
        $this->assertStringContainsString('FN:Thandi Mokoena', $body);
        $this->assertStringContainsString('TEL;TYPE=CELL,VOICE:082 123 4567', $body);
        $this->assertStringContainsString('PHOTO;ENCODING=b;TYPE=JPEG:', $body);

        $this->call('POST', '/card/thandi-mokoena/track', [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'whatsapp')->assertNoContent();
        $this->actingAs($staff->user);
        $stats = $this->getJson('/api/v1/cards/me')->json('stats.totals');
        $this->assertSame(1, $stats['whatsapp']);
        $this->assertSame(1, $stats['save']);
    }

    public function test_enquiry_form_creates_a_lead_for_the_agent_and_notifies_them(): void
    {
        Mail::fake();
        $staff = $this->makeAgent(name: 'Thandi Mokoena');
        $card = AgentCard::forStaff($staff);
        $listing = Listing::create(['title' => 'Garden cottage', 'suburb' => 'Lonehill', 'price' => 1200000, 'agent_id' => $staff->id]);

        $this->postJson('/card/thandi-mokoena/lead', ['t' => $this->token(), 'name' => 'Pieter Botha', 'phone' => '083 555 1234', 'email' => 'pieter@example.com',
            'intent' => 'svc-bond-application', 'area' => 'Fourways', 'budget' => 'R2m', 'message' => 'Looking for 3 beds near schools', 'contact_by' => 'whatsapp', 'marketing' => '1'])
            ->assertOk()->assertJsonPath('ok', true);

        $lead = Lead::sole();
        $this->assertSame('business_card', $lead->source);
        $this->assertSame($staff->id, $lead->assigned_agent_id);
        $this->assertSame('Bond application · Fourways · Budget R2m', $lead->interest_description);
        $this->assertStringContainsString('Looking for 3 beds near schools', $lead->enquiry);
        $this->assertTrue($lead->marketing_consent);
        $this->assertSame(1, AppNotification::where('user_id', $staff->user_id)->count());
        $this->assertDatabaseHas('email_log', ['to' => $staff->user->email, 'status' => 'sent']);
        $this->assertDatabaseHas('email_log', ['to' => 'pieter@example.com', 'status' => 'sent']);

        // Same person again (about a listing) → the lead is updated, not duplicated.
        $this->postJson('/card/thandi-mokoena/lead', ['t' => $this->token(), 'name' => 'Pieter', 'phone' => '+27 83 555 1234', 'intent' => 'svc-bond-application', 'listing_id' => $listing->id])->assertOk();
        $this->assertSame(1, Lead::count());
        $this->assertStringStartsWith('Interested in: Garden cottage', Lead::sole()->interest_description);
        $this->assertStringContainsString('— Earlier —', Lead::sole()->enquiry);

        // The agent sees it in their leads with the new source.
        $this->actingAs($staff->user);
        $this->getJson('/api/v1/leads')->assertOk()->assertJsonPath('data.0.source_label', 'Digital business card');
        $this->assertSame(2, $this->getJson('/api/v1/cards/me')->json('stats.totals.lead'));
        $this->app['auth']->forgetGuards();

        // Validation: needs a way to reply.
        $this->postJson('/card/thandi-mokoena/lead', ['t' => $this->token(), 'name' => 'No Contact', 'intent' => 'svc-pre-approval'])->assertStatus(422);
        // Bots: honeypot filled, or sent instantly — looks fine, but nothing is saved.
        $this->postJson('/card/thandi-mokoena/lead', ['t' => $this->token(), 'name' => 'Bot', 'phone' => '0821111111', 'intent' => 'svc-bond-application', 'company_url' => 'http://spam'])->assertOk();
        $this->postJson('/card/thandi-mokoena/lead', ['t' => $this->token(0), 'name' => 'Bot', 'phone' => '0821111112', 'intent' => 'svc-bond-application'])->assertOk();
        $this->postJson('/card/thandi-mokoena/lead', ['name' => 'Bot', 'phone' => '0821111113', 'intent' => 'svc-bond-application'])->assertOk();
        $this->assertSame(1, Lead::count());
    }

    public function test_slugs_privacy_and_admin_access(): void
    {
        $a = $this->makeAgent(name: 'Jane Doe');
        $b = $this->makeAgent(name: 'Jane Doe');
        $this->assertSame('jane-doe', AgentCard::forStaff($a)->slug);
        $this->assertSame('jane-doe-2', AgentCard::forStaff($b)->slug);

        $this->actingAs($b->user);
        $this->putJson('/api/v1/cards/me', ['slug' => 'jane-doe'])->assertStatus(422);
        $this->putJson('/api/v1/cards/me', ['slug' => 'Jane Sandton'])->assertStatus(422);
        $this->putJson('/api/v1/cards/me', ['slug' => 'jane-sandton'])->assertOk()->assertJsonPath('url', url('/card/jane-sandton'));
        $this->getJson('/api/v1/cards/'.$a->id)->assertForbidden(); // agents only edit their own
        $this->getJson('/api/v1/cards')->assertForbidden();

        // Unpublished or terminated → friendly "not available" page.
        $this->putJson('/api/v1/cards/me', ['published' => false])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->get('/card/jane-sandton')->assertNotFound()->assertSee('business card isn');
        $this->postJson('/card/jane-sandton/lead', ['t' => $this->token(), 'name' => 'X', 'phone' => '0820000000', 'intent' => 'svc-bond-application'])->assertNotFound();
        $a->update(['status' => 'terminated']);
        $this->get('/card/jane-doe')->assertNotFound();
        $this->get('/card/nobody-here')->assertNotFound();

        $admin = $this->makeUser('admin');
        $this->actingAs($admin);
        $this->putJson('/api/v1/cards/'.$b->id, ['published' => true, 'headline' => 'Set by admin'])->assertOk()->assertJsonPath('card.headline', 'Set by admin');
        $this->putJson('/api/v1/cards-company', ['company_website' => 'mackenziebonds.com', 'company_phone' => '011 000 0000'])
            ->assertOk()->assertJsonPath('company_website', 'https://mackenziebonds.com');
        $list = $this->getJson('/api/v1/cards')->assertOk()->json('cards');
        $this->assertCount(1, $list, 'terminated staff are left out');
        $this->app['auth']->forgetGuards();
        $this->get('/card/jane-sandton')->assertOk()->assertSee('mackenziebonds.com');
    }
}
