<?php

namespace Tests\Feature;

use App\Services\Notifier;
use App\Services\Push;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The bell's notifications also reach the person's phone (Expo push), opening the right screen. */
class PushNotificationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_phone_registration_push_and_forgetting_uninstalled_phones(): void
    {
        $this->seedReference();
        $agent = $this->makeAgent()->user;
        $this->actingAs($agent);
        $this->postJson('/api/v1/me/push-token', ['token' => 'not-a-token'])->assertUnprocessable();
        $this->postJson('/api/v1/me/push-token', ['token' => 'ExponentPushToken[abc123]', 'platform' => 'ios', 'device' => 'iPhone 15'])->assertNoContent();
        $this->postJson('/api/v1/me/push-token', ['token' => 'ExponentPushToken[abc123]', 'platform' => 'ios'])->assertNoContent(); // again: still one
        $this->assertSame(1, DB::table('push_tokens')->count());

        Http::fake(['exp.host/*' => Http::response(['data' => [['status' => 'error', 'details' => ['error' => 'DeviceNotRegistered']]]])]);
        $this->actingAs($this->makeUser('admin'));
        app(Notifier::class)->send($agent, 'deal', 'Deal moved to Offer Made', '12 Oak Street', '/sales/DealDetail.html?id=5');
        $this->assertSame(1, app(Push::class)->flush());
        Http::assertSent(fn (Request $r) => $r[0]['to'] === 'ExponentPushToken[abc123]' && $r[0]['title'] === 'Deal moved to Offer Made' && $r[0]['data']['url'] === '/deal/5');
        $this->assertSame(0, DB::table('push_tokens')->count()); // the app was uninstalled

        // Sign-out on the phone stops notifications.
        $this->actingAs($agent);
        $this->postJson('/api/v1/me/push-token', ['token' => 'ExponentPushToken[def456]'])->assertNoContent();
        $this->deleteJson('/api/v1/me/push-token')->assertNoContent();
        $this->assertSame(0, DB::table('push_tokens')->count());
        $this->assertSame('/tasks', Push::appRoute('/work/Tasks.html?scope=given'));
    }
}
