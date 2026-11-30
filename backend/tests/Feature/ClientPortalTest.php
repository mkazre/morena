<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Bank;
use App\Models\Deal;
use App\Models\EmailLog;
use App\Models\Lead;
use App\Models\PipelineStage;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Mackenzie Bonds client portal: apply without an account, register to submit, and follow the bond through to approval. */
class ClientPortalTest extends TestCase
{
    use RefreshDatabase;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        $this->seedReference();
        $this->withHeader('Referer', 'http://localhost:8000/client/');
        $this->key = str_repeat('a1b2c3d4', 6);
    }

    /** Switch who is signed in (clears the session the portal's own sign-in left behind). */
    private function as(?User $u): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        if ($u) {
            $this->actingAs($u);
        }
    }

    private function answers(array $extra = []): array
    {
        return array_merge([
            'full_name' => 'Thandeka Mokoena', 'id_number' => '8001015009087', 'cell' => '082 555 1234', 'email' => 'thandeka@example.com',
            'citizenship' => 'South African citizen', 'marital_status' => 'Married in community of property',
            'employment_type' => 'Salaried (permanent)', 'gross_income' => '52000', 'net_income' => '38 500', 'monthly_expenses' => '12000', 'monthly_debt' => '3500',
            'joint' => 'No', 'purchase_type' => 'An existing home', 'property_address' => '12 Jacaranda Street, Sinoville', 'erf_number' => '1234',
            'purchase_price' => '1450000', 'loan_amount' => '1300000', 'otp_signed' => 'Yes', 'banks' => ['Absa', 'FNB'],
        ], $extra);
    }

    public function test_a_client_applies_registers_submits_and_follows_it_to_an_accepted_offer(): void
    {
        $consultant = $this->makeAgent(name: 'Lesedi Legong');

        // Public info: services, client types, the consultant to choose from.
        $info = $this->getJson('/api/v1/portal/info')->assertOk();
        $this->assertSame('Mackenzie Bonds', $info->json('company.name'));
        $this->assertContains('bond-application', collect($info->json('services'))->pluck('slug')->all());
        $this->assertContains('estate_agent', collect($info->json('client_types'))->pluck('key')->all());
        $this->assertSame('Lesedi Legong', $info->json('consultants.0.name'));
        $form = $this->getJson('/api/v1/portal/services/bond-application')->assertOk();
        $this->assertGreaterThan(20, count($form->json('fields')));

        // Draft without an account: the documents follow the answers (married → marriage certificate; salaried → payslips).
        $draft = $this->withHeader('X-Draft-Token', $this->key)->postJson('/api/v1/portal/drafts', ['service' => 'bond-application', 'client_type' => 'individual', 'answers' => $this->answers()])->assertOk();
        $docs = collect($draft->json('documents'))->pluck('name');
        $this->assertContains('Marriage certificate', $docs);
        $this->assertContains('Latest 3 months payslips', $docs);
        $this->assertContains('Signed offer to purchase', $docs);
        $this->assertNotContains('Antenuptial contract', $docs);
        $this->assertNotContains('Trust deed and amendments', $docs);
        $id = $draft->json('id');

        // Changing an answer changes the list.
        $docs = collect($this->withHeader('X-Draft-Token', $this->key)->putJson('/api/v1/portal/drafts/'.$id, ['answers' => $this->answers(['marital_status' => 'Single', 'employment_type' => 'Self-employed / business owner'])])->json('documents'))->pluck('name');
        $this->assertNotContains('Marriage certificate', $docs);
        $this->assertContains('Latest 2 years annual financial statements', $docs);
        $this->assertNotContains('Latest 3 months payslips', $docs);
        $draft = $this->withHeader('X-Draft-Token', $this->key)->putJson('/api/v1/portal/drafts/'.$id, ['answers' => $this->answers()])->assertOk();

        // Upload before having an account.
        $idDoc = collect($draft->json('documents'))->firstWhere('name', 'Certified copy of ID');
        $this->withHeader('X-Draft-Token', $this->key)->post('/api/v1/portal/drafts/'.$id.'/documents/'.$idDoc['id'].'/files', ['files' => [UploadedFile::fake()->create('id.pdf', 80, 'application/pdf')]], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('status', 'uploaded');

        // Somebody else's browser cannot see it.
        $this->withHeader('X-Draft-Token', str_repeat('z', 48))->getJson('/api/v1/portal/drafts/'.$id)->assertNotFound();

        // Register (choosing the kind of client), confirm the email with the code.
        $this->postJson('/api/v1/client/register', ['name' => 'Thandeka Mokoena', 'email' => 'thandeka@example.com', 'phone' => '082 555 1234', 'password' => 'Bond-ready-2026',
            'client_type' => 'individual', 'popia' => true])->assertOk()->assertJsonPath('verify_email', true);
        $client = User::where('email', 'thandeka@example.com')->firstOrFail();
        $this->assertTrue($client->hasRole('client'));
        $this->assertNull($client->email_verified_at);
        preg_match('/code is (\d{6})/', EmailLog::where('to', 'thandeka@example.com')->latest('id')->value('body'), $m);
        $this->postJson('/api/v1/client/verify', ['email' => 'thandeka@example.com', 'code' => '000000'])->assertUnprocessable();
        $this->postJson('/api/v1/client/verify', ['email' => 'thandeka@example.com', 'code' => $m[1]])->assertOk()->assertJsonPath('user.client_type', 'individual');
        $this->assertNotNull($client->fresh()->email_verified_at);

        // Claim and submit: consents are required.
        $this->as($client);
        $this->withHeader('X-Draft-Token', $this->key)->postJson('/api/v1/client/drafts/'.$id.'/claim')->assertOk();
        $this->postJson('/api/v1/client/drafts/'.$id.'/submit', ['consents' => ['popia' => true]])->assertUnprocessable();
        $done = $this->postJson('/api/v1/client/drafts/'.$id.'/submit', ['consents' => ['popia' => true, 'declaration' => true, 'credit_check' => true]])->assertOk();
        $ref = $done->json('reference');
        $this->assertMatchesRegularExpression('/^MB-\d{4}-\d{5}$/', $ref);
        $this->assertSame('Lesedi Legong', $done->json('consultant.name'));
        $this->assertSame('Application received', $done->json('tracker.0.label'));
        $this->assertSame('current', $done->json('tracker.0.state'));

        $app = Application::where('reference', $ref)->firstOrFail();
        $deal = Deal::findOrFail($app->deal_id);
        $this->assertSame('New application', $deal->stage->name);
        $this->assertSame(1300000.0, (float) $deal->loan_amount);
        $this->assertSame(1450000.0, (float) $deal->purchase_price);
        $this->assertSame('12 Jacaranda Street, Sinoville', $deal->property_address);
        $this->assertSame($consultant->id, $deal->selling_agent_id);
        $this->assertSame($client->id, $deal->client_user_id);
        $this->assertSame('portal', Lead::find($deal->lead_id)->source);
        $this->assertTrue(EmailLog::where('to', 'thandeka@example.com')->where('subject', 'like', '%'.$ref.'%')->exists());

        // A client can never reach staff data.
        $this->getJson('/api/v1/deals')->assertForbidden();
        $this->getJson('/api/v1/documents')->assertForbidden();
        $this->getJson('/api/v1/applications')->assertForbidden();
        $this->getJson('/api/v1/client/applications')->assertOk()->assertJsonPath('data.0.reference', $ref);

        // The consultant: sees it, rejects a document with a reason, asks for one more, sends a message.
        $this->as($consultant->user);
        $this->getJson('/api/v1/applications')->assertOk()->assertJsonPath('data.0.reference', $ref)->assertJsonPath('data.0.to_check', 1);
        $panel = $this->getJson('/api/v1/deals/'.$deal->id.'/application')->assertOk();
        $idDocId = collect($panel->json('documents'))->firstWhere('name', 'Certified copy of ID')['id'];
        $this->putJson('/api/v1/applications/documents/'.$idDocId, ['status' => 'rejected'])->assertStatus(422);
        $this->putJson('/api/v1/applications/documents/'.$idDocId, ['status' => 'rejected', 'note' => 'The certification stamp is older than 3 months.'])->assertOk();
        $this->assertTrue(EmailLog::where('to', 'thandeka@example.com')->where('subject', 'like', 'Please upload again%')->exists());
        $this->postJson('/api/v1/applications/'.$app->id.'/documents', ['name' => 'Latest bonus letter'])->assertOk();
        $this->postJson('/api/v1/applications/'.$app->id.'/messages', ['body' => 'Hi Thandeka, please send a freshly certified ID.'])->assertOk();

        // Submit to two banks: the deal moves to "Submitted to banks".
        [$absa, $fnb] = [Bank::where('name', 'Absa')->first(), Bank::where('name', 'FNB')->first()];
        $subs = $this->postJson('/api/v1/deals/'.$deal->id.'/submissions', ['bank_ids' => [$absa->id, $fnb->id]])->assertOk();
        $this->assertCount(2, $subs->json('data'));
        $this->assertSame('Submitted to banks', $deal->fresh()->stage->name);
        $s1 = $subs->json('data.0.id');
        $s2 = $subs->json('data.1.id');

        // FNB declines; Absa approves → "Loan amount approved", the client hears about the offer.
        $this->putJson('/api/v1/submissions/'.$s2, ['status' => 'declined', 'decline_reason' => 'Affordability'])->assertOk();
        $this->putJson('/api/v1/submissions/'.$s1, ['status' => 'approved'])->assertStatus(422); // needs the amount
        $this->putJson('/api/v1/submissions/'.$s1, ['status' => 'approved', 'approved_amount' => 1250000, 'interest_rate' => 10.25, 'prime_offset' => -0.25, 'term_months' => 240, 'monthly_instalment' => 12271])->assertOk();
        $this->assertSame('Loan amount approved', $deal->fresh()->stage->name);
        $this->assertTrue(EmailLog::where('to', 'thandeka@example.com')->where('subject', 'like', 'Good news%Absa%')->exists());

        // The client sees the offer and says they want it.
        $this->as($client);
        $view = $this->getJson('/api/v1/client/applications/'.$ref)->assertOk();
        $this->assertSame('approved', $view->json('status'));
        $this->assertSame('Absa', $view->json('offers.0.bank'));
        $this->assertSame(1250000.0, (float) $view->json('offers.0.approved_amount'));
        $this->assertSame(1, $view->json('banks.declined'));
        $this->assertSame('rejected', collect($view->json('documents'))->firstWhere('name', 'Certified copy of ID')['status']);
        $this->assertNotNull(collect($view->json('documents'))->firstWhere('name', 'Latest bonus letter'));
        $this->assertSame('Hi Thandeka, please send a freshly certified ID.', $view->json('messages.0.body'));
        $this->postJson('/api/v1/client/applications/'.$ref.'/offers/'.$s1.'/interest')->assertOk();

        // The consultant accepts it: approved amount and bank on the deal, which moves to "Grant accepted".
        $this->as($consultant->user);
        $this->postJson('/api/v1/submissions/'.$s1.'/accept')->assertOk();
        $deal->refresh();
        $this->assertSame('Grant accepted', $deal->stage->name);
        $this->assertSame(1250000.0, (float) $deal->approved_amount);
        $this->assertSame($absa->id, $deal->accepted_bank_id);
        $this->assertSame(1250000.0, (float) $deal->sale_value); // the bank's fee is on the registered bond

        // Moving the stage emails the client (if the stage says so) and updates their tracker.
        $this->postJson('/api/v1/deals/'.$deal->id.'/advance-stage')->assertOk();
        $this->assertTrue(EmailLog::where('to', 'thandeka@example.com')->where('subject', 'like', '%With the attorneys%')->exists());
        $this->as($client);
        $this->assertSame('With the attorneys', $this->getJson('/api/v1/client/applications/'.$ref)->json('stage'));
    }

    public function test_an_estate_agent_applies_for_a_buyer_who_gets_their_own_updates(): void
    {
        $this->makeAgent();
        $agent = User::factory()->create(['email' => 'pieter@agency.co.za', 'status' => 'active', 'email_verified_at' => now()]);
        $agent->assignRole('client');
        $agent->clientProfile()->create(['client_type' => 'estate_agent', 'organisation' => 'Sinoville Realty', 'phone' => '0821112222']);
        $this->as($agent);

        // Partners must give their client's details.
        $d = $this->postJson('/api/v1/portal/drafts', ['service' => 'pre-approval', 'answers' => $this->answers()])->assertOk();
        $this->postJson('/api/v1/client/drafts/'.$d->json('id').'/submit', ['consents' => ['popia' => true, 'declaration' => true, 'credit_check' => true]])
            ->assertUnprocessable()->assertJsonValidationErrors(['client_name', 'client_email']);
        $this->putJson('/api/v1/portal/drafts/'.$d->json('id'), ['answers' => $this->answers(['client_name' => 'Johan Botha', 'client_email' => 'johan@example.com', 'client_phone' => '083 444 5555'])])->assertOk();
        $done = $this->postJson('/api/v1/client/drafts/'.$d->json('id').'/submit', ['consents' => ['popia' => true, 'declaration' => true, 'credit_check' => true]])->assertOk();
        $this->assertSame('Johan Botha', $done->json('applicant'));
        $deal = Deal::find(Application::where('reference', $done->json('reference'))->value('deal_id'));
        $this->assertSame($agent->id, $deal->referrer_user_id);
        $this->assertNull($deal->client_user_id);
        // Both the agent and the buyer get the confirmation.
        $this->assertTrue(EmailLog::where('to', 'johan@example.com')->exists());
        $this->assertTrue(EmailLog::where('to', 'pieter@agency.co.za')->where('subject', 'like', 'We have your application%')->exists());
    }

    public function test_admins_build_a_new_service_with_conditional_questions_and_documents(): void
    {
        $this->actingAs($this->makeUser('admin'));
        $s = $this->postJson('/api/v1/intake/services', ['name' => 'Vacant land loan', 'summary' => 'Buy a plot now, build later.'])->assertOk();
        $sid = $s->json('id');
        $this->postJson("/api/v1/intake/services/$sid/fields", ['label' => 'Is the land zoned residential?', 'type' => 'yesno', 'required' => true])->assertOk();
        $this->postJson("/api/v1/intake/services/$sid/fields", ['label' => 'Zoning', 'type' => 'select'])->assertStatus(422); // a drop-down needs choices
        $key = Service::find($sid)->fields->first()->key;
        $this->postJson("/api/v1/intake/services/$sid/documents", ['name' => 'Zoning certificate', 'show_if' => [['field' => $key, 'op' => 'is', 'value' => 'Yes']]])->assertOk();
        $this->postJson("/api/v1/intake/services/$sid/documents", ['name' => 'Company resolution', 'client_types' => ['company']])->assertOk();

        // It shows on the public side, and its documents follow the answers and the kind of client.
        $this->assertContains('vacant-land-loan', collect($this->getJson('/api/v1/portal/info')->json('services'))->pluck('slug')->all());
        $this->as(null);
        $this->withHeader('X-Draft-Token', $this->key);
        $names = fn ($r) => collect($r->assertOk()->json("documents"))->pluck("name")->all();
        $this->assertSame([], $names($this->postJson('/api/v1/portal/drafts', ['service' => 'vacant-land-loan', 'client_type' => 'individual', 'answers' => [$key => 'No']])));
        $this->assertSame(['Zoning certificate'], $names($this->postJson('/api/v1/portal/drafts', ['service' => 'vacant-land-loan', 'client_type' => 'individual', 'answers' => [$key => 'Yes']])));
        $this->assertSame(['Zoning certificate', 'Company resolution'], $names($this->postJson('/api/v1/portal/drafts', ['service' => 'vacant-land-loan', 'client_type' => 'company', 'answers' => [$key => 'Yes']])));

        // Questions others depend on can't be deleted; a used service is switched off instead of deleted.
        $this->as($this->makeUser('admin'));
        $fid = Service::find($sid)->fields->first()->id;
        $this->deleteJson("/api/v1/intake/services/$sid/fields/$fid")->assertStatus(422);
        Application::create(['service_id' => $sid, 'status' => 'submitted', 'submitted_at' => now()]);
        $this->deleteJson("/api/v1/intake/services/$sid")->assertOk()->assertJsonPath('archived', true);
        $this->assertFalse(Service::find($sid)->active);
    }

    public function test_agents_cannot_change_the_intake_setup_and_stages_carry_client_labels(): void
    {
        $this->actingAs($this->makeAgent()->user);
        $this->postJson('/api/v1/intake/services', ['name' => 'X'])->assertForbidden();
        $this->assertSame('Loan amount approved', PipelineStage::where('client_label', 'Approved')->value('name'));
        $this->assertSame(11, PipelineStage::count());
        // A bond originator's fee is a percentage of the registered bond (0.5% unless changed), not a 6% sales commission.
        \Database\Seeders\MackenzieSeeder::install();
        $this->assertSame(0.5, (float) \App\Models\CommissionSetting::current()->base_rate_percent);
    }
}
