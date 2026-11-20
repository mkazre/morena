<?php

namespace Tests\Feature;

use App\Models\Deal;
use App\Models\Lead;
use App\Models\PipelineStage;
use App\Services\Webhooks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** API keys (read-only vs read & write, never admin areas) and signed webhooks. */
class DeveloperApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_keys_and_signed_webhooks(): void
    {
        $this->seedReference();
        $admin = $this->makeUser('admin');
        $this->actingAs($admin);

        $ro = $this->postJson('/api/v1/developer/keys', ['name' => 'Website'])->assertOk()->json('key');
        $rw = $this->postJson('/api/v1/developer/keys', ['name' => 'Zapier', 'write' => true])->assertOk()->json('key');
        $this->getJson('/api/v1/developer')->assertOk()->assertJsonCount(2, 'keys')->assertJsonPath('keys.0.name', 'Zapier')->assertJsonPath('keys.0.write', true);

        $this->postJson('/api/v1/developer/webhooks', ['url' => 'http://localhost/hook', 'events' => ['lead.created']])->assertUnprocessable();
        $this->postJson('/api/v1/developer/webhooks', ['url' => 'https://hooks.example.com/crm', 'events' => ['bogus']])->assertUnprocessable();
        $secret = $this->postJson('/api/v1/developer/webhooks', ['url' => 'https://hooks.example.com/crm', 'events' => ['lead.created', 'deal.stage_changed']])->assertOk()->json('secret');
        $this->assertStringStartsWith('whsec_', $secret);
        $this->assertStringNotContainsString($secret, (string) DB::table('webhooks')->value('secret')); // stored encrypted

        // Keys act like their maker, within limits.
        $this->app['auth']->forgetGuards();
        $call = function (string $method, string $uri, $key, array $data = []) {
            $this->app['auth']->forgetGuards(); // each request with its own key

            return $this->json($method, $uri, $data, ['Authorization' => 'Bearer '.$key]);
        };
        $call('GET', '/api/v1/leads', $ro)->assertOk();
        $call('POST', '/api/v1/leads', $ro, ['name' => 'Via API', 'source' => 'website'])->assertForbidden()->assertJsonPath('message', 'This API key is read-only.');
        $call('GET', '/api/v1/developer', $rw)->assertForbidden();
        $call('POST', '/api/v1/users/invite', $rw, ['name' => 'X', 'email' => 'x@y.test', 'role' => 'admin'])->assertForbidden();

        $down = false;
        Http::fake(function () use (&$down) { return $down ? Http::response('down', 500) : Http::response("ok"); });
        $call('POST', '/api/v1/leads', $rw, ['name' => 'Via API', 'source' => 'website'])->assertCreated();
        app(Webhooks::class)->flush();
        Http::assertSent(function (Request $r) use ($secret) {
            $sig = 'sha256='.hash_hmac('sha256', $r->header('X-Webhook-Timestamp')[0].'.'.$r->body(), $secret);

            return $r->url() === 'https://hooks.example.com/crm' && $r->header('X-Webhook-Event')[0] === 'lead.created'
                && $r->header('X-Webhook-Signature')[0] === $sig && $r['data']['lead']['name'] === 'Via API';
        });

        // Failing receivers are switched off after 10 tries.
        $down = true;
        foreach (range(1, 10) as $i) {
            Lead::create(['name' => 'L'.$i, 'source' => 'website']);
            app(Webhooks::class)->flush();
        }
        $this->assertFalse((bool) DB::table('webhooks')->value('active'));
        $this->assertSame(500, (int) DB::table('webhooks')->value('last_status'));

        // Revoked keys stop working.
        $this->actingAs($admin);
        $id = DB::table('personal_access_tokens')->where('name', 'API: Website')->value('id');
        $this->deleteJson('/api/v1/developer/keys/'.$id)->assertNoContent();
        $this->app['auth']->forgetGuards();
        $call('GET', '/api/v1/leads', $ro)->assertUnauthorized();
    }
}
