<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Client;
use App\Models\EmailLog;
use App\Models\Lead;
use App\Services\ClientBook;
use App\Services\DealService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ClientDatabaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        $this->withHeader('Referer', 'http://localhost:8000/auth/Login.html');
        Storage::fake('local');
        config(['mail.default' => 'array']);
    }

    public function test_deals_leads_and_csv_fill_the_client_book_without_duplicates(): void
    {
        $agent = $this->makeAgent();
        $deals = app(DealService::class);
        $deal = $deals->create(['property_title' => '9 Acacia St, Akasia', 'sale_value' => 1_500_000, 'selling_agent_id' => $agent->id,
            'seller_name' => 'Johan Botha', 'seller_id_number' => '7505055009081', 'seller_email' => 'johan@example.com',
            'buyer_name' => 'Ayanda Zulu', 'buyer_phone' => '+27 82 111 2222'], null);
        $this->assertSame(2, Client::count());
        $seller = Client::where('name', 'Johan Botha')->first();
        $this->assertSame(['seller'], $seller->groups);
        $this->assertSame('deal', $seller->source);

        // Re-saving the deal doesn't duplicate; registering it records the anniversary date.
        while ($deal->fresh()->status !== 'closed') {
            $deals->advance($deal->fresh(), null);
        }
        $this->assertSame(2, Client::count());
        $this->assertSame(now()->toDateString(), $seller->properties()->first()->registered_on->toDateString());

        $admin = $this->makeUser('admin');
        $this->actingAs($admin);
        // Property24 enquiry already in the CRM as a lead — and the same buyer by phone.
        Lead::create(['name' => 'Ayanda Zulu', 'phone' => '082 111 2222', 'source' => 'portal', 'interest_description' => '3-bed Akasia', 'marketing_consent' => true]);
        Lead::create(['name' => 'Peter Pan', 'email' => 'peter@example.com', 'source' => 'portal']);
        $r = $this->postJson('/api/v1/clients/sync', ['leads' => 'portal'])->assertOk()->json();
        $this->assertSame(['added' => 1, 'updated' => 1], $r['leads']);
        $ayanda = Client::where('name', 'Ayanda Zulu')->first();
        $this->assertEqualsCanonicalizing(['buyer', 'prospect'], $ayanda->groups);
        $this->assertTrue($ayanda->marketing_consent);
        $this->assertSame('property24', Client::where('name', 'Peter Pan')->value('source'));

        // CSV in Property24 style: first name + surname, contact number; matching by email updates instead of duplicating.
        $csv = "First Name,Surname,Email Address,Contact Number,Suburb,Message\nPeter,Pan,PETER@example.com,0830000000,Montana,Looking for a flat\nLindiwe,Nkosi,lindiwe@example.com,0721234567,Akasia,Investor\n,,,,,\n";
        $file = UploadedFile::fake()->createWithContent('p24.csv', $csv);
        $r = $this->post('/api/v1/clients/import', ['file' => $file, 'source' => 'property24', 'group' => 'prospect', 'consent' => '1'], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertSame(1, $r['added']);
        $this->assertSame(1, $r['updated']);
        $this->assertSame('Montana', Client::where('name', 'Peter Pan')->value('area'));

        // Search by ID number, phone in any format, and group filter.
        $this->assertSame('Johan Botha', $this->getJson('/api/v1/clients?search=7505055009081')->json('data.0.name'));
        $this->assertSame('Ayanda Zulu', $this->getJson('/api/v1/clients?search='.urlencode('082 111 2222'))->json('data.0.name'));
        $this->assertCount(3, $this->getJson('/api/v1/clients?group=prospect')->json('data'));
        $this->postJson('/api/v1/clients', ['name' => 'Dup', 'email' => 'johan@example.com'])->assertStatus(409);

        // Agents can't open the company database.
        $this->actingAs($agent->user);
        $this->getJson('/api/v1/clients')->assertForbidden();
    }

    public function test_birthday_and_anniversary_emails_and_popia_opt_out(): void
    {
        Mail::fake();
        $book = app(ClientBook::class);
        $customer = Client::create(['name' => 'Thandi Mokoena', 'email' => 'thandi@example.com', 'date_of_birth' => now()->subYears(40)->toDateString(), 'groups' => ['buyer']]);
        $customer->properties()->create(['role' => 'buyer', 'property' => '4 Rose Lane', 'registered_on' => now()->subYears(3)->toDateString()]);
        // A prospect without consent gets no marketing email; one who opted out neither.
        Client::create(['name' => 'No Consent', 'email' => 'nc@example.com', 'date_of_birth' => now()->subYears(30)->toDateString(), 'groups' => ['prospect']]);

        $r = $book->sendCelebrations();
        $this->assertCount(2, $r['birthdays']);
        $this->assertCount(1, $r['anniversaries']);
        $this->assertSame(3, $r['anniversaries'][0]['years']);
        $this->assertSame(2, $r['emailed']); // Thandi: birthday + anniversary
        $this->assertSame(2, EmailLog::where('related_type', Client::class)->where('related_id', $customer->id)->count());
        $this->assertStringContainsString('Happy 3 years in your home, Thandi', EmailLog::where('subject', 'like', '%years%')->value('subject'));
        $this->assertSame(0, $book->sendCelebrations()['emailed']); // once a year

        // Opt-out link in the email → page → deactivated, admins told.
        $this->get('/optout/'.$customer->optout_token)->assertOk()->assertSee('Stop marketing messages?');
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class);
        $admin = $this->makeUser('admin');
        $this->post('/optout/'.$customer->optout_token, ['reason' => 'Moved overseas'])->assertOk()->assertSee('unsubscribed');
        $customer->refresh();
        $this->assertFalse($customer->is_active);
        $this->assertNotNull($customer->opted_out_at);
        $this->assertFalse($customer->canMarket());
        $this->assertSame(1, \App\Models\AppNotification::where('user_id', $admin->id)->where('type', 'optout')->count());
    }

    public function test_group_mailing_is_sent_in_batches_with_opt_out_and_flyer(): void
    {
        $admin = $this->makeUser('admin');
        $this->actingAs($admin);
        foreach (range(1, 5) as $i) {
            Client::create(['name' => "Seller $i", 'email' => "s$i@example.com", 'groups' => ['seller'], 'marketing_consent' => true, 'area' => $i <= 3 ? 'Akasia' : 'Pretoria']);
        }
        Client::create(['name' => 'Opted', 'email' => 'o@example.com', 'groups' => ['seller'], 'marketing_consent' => true, 'opted_out_at' => now()]);
        Client::create(['name' => 'Buyer', 'email' => 'b@example.com', 'groups' => ['buyer'], 'marketing_consent' => true]);

        $this->assertSame(3, $this->getJson('/api/v1/clients/audience?groups[]=seller&area=Akasia')->json('count'));
        $c = $this->post('/api/v1/clients/campaigns', ['subject' => 'New stock in {area}', 'body' => "Hi {first_name}\nSee our new listings.", 'groups' => ['seller'],
            'flyer' => UploadedFile::fake()->image('flyer.png', 600, 800), 'send' => '1'], ['Accept' => 'application/json']);
        $c = $c->assertOk()->json();
        $this->assertSame('sending', $c['status']);
        $this->assertSame(5, $c['total']); // opted-out and other groups excluded

        $this->artisan('morena:send-mailings', ['--limit' => 2])->assertSuccessful();
        $this->assertSame(2, Campaign::find($c['id'])->sent);
        $this->artisan('morena:send-mailings')->assertSuccessful();
        $camp = Campaign::find($c['id']);
        $this->assertSame('sent', $camp->status);
        $this->assertSame(5, $camp->sent);
        $log = EmailLog::where('to', 's1@example.com')->first();
        $this->assertSame('New stock in Akasia', $log->subject);
        $this->assertStringStartsWith('Hi Seller', $log->body);
        $this->postJson("/api/v1/clients/campaigns/{$c['id']}/send")->assertStatus(422); // not twice
    }
}
