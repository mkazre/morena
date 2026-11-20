<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\Webhooks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Settings → Developers (admins, "api" module): API keys for the agency's own systems, and webhooks.
 * An API key acts as the admin who made it; read-only keys can't change anything.
 */
class DeveloperController extends Controller
{
    public function index(Request $request)
    {
        $keys = DB::table('personal_access_tokens')->where('tokenable_type', \App\Models\User::class)->where('name', 'like', 'API: %')
            ->orderByDesc('id')->get(['id', 'tokenable_id', 'name', 'abilities', 'last_used_at', 'created_at'])
            ->map(fn ($k) => ['id' => $k->id, 'name' => substr($k->name, 5), 'write' => in_array('api:write', json_decode($k->abilities, true) ?: [], true),
                'owner' => DB::table('users')->where('id', $k->tokenable_id)->value('name'), 'last_used_at' => $k->last_used_at, 'created_at' => $k->created_at]);

        return [
            'keys' => $keys, 'events' => Webhooks::EVENTS, 'base_url' => url('/api/v1'),
            'webhooks' => DB::table('webhooks')->orderByDesc('id')->get()->map(fn ($h) => ['id' => $h->id, 'url' => $h->url, 'events' => json_decode($h->events, true),
                'active' => (bool) $h->active, 'failures' => $h->failures, 'last_status' => $h->last_status, 'last_sent_at' => $h->last_sent_at]),
        ];
    }

    public function createKey(Request $request)
    {
        $d = $request->validate(['name' => ['required', 'string', 'max:60'], 'write' => ['boolean']]);
        $token = $request->user()->createToken('API: '.$d['name'], ($d['write'] ?? false) ? ['api:read', 'api:write'] : ['api:read']);
        AuditLog::write('settings', 'API key "'.$d['name'].'" created'.(($d['write'] ?? false) ? ' (read & write)' : ' (read only)'));

        return ['key' => $token->plainTextToken, 'message' => 'Copy this key now — it is shown only once.'];
    }

    public function revokeKey(int $id)
    {
        $name = DB::table('personal_access_tokens')->where('id', $id)->where('name', 'like', 'API: %')->value('name');
        abort_unless($name, 404);
        DB::table('personal_access_tokens')->where('id', $id)->delete();
        AuditLog::write('settings', 'API key "'.substr($name, 5).'" revoked');

        return response()->noContent();
    }

    private function hookData(Request $request): array
    {
        $d = $request->validate(['url' => ['required', 'url', 'max:500'], 'events' => ['required', 'array', 'min:1'], 'events.*' => [Rule::in(array_keys(Webhooks::EVENTS))],
            'active' => ['boolean']]);
        abort_if($why = Webhooks::urlProblem($d['url']), 422, $why);

        return ['url' => $d['url'], 'events' => json_encode(array_values(array_unique($d['events']))), 'active' => $d['active'] ?? true];
    }

    public function createHook(Request $request)
    {
        $secret = 'whsec_'.Str::random(40);
        $id = DB::table('webhooks')->insertGetId($this->hookData($request) + ['secret' => encrypt($secret), 'created_by' => $request->user()->id,
            'created_at' => now(), 'updated_at' => now()]);
        AuditLog::write('settings', 'Webhook added: '.$request->input('url'));

        return ['id' => $id, 'secret' => $secret, 'message' => 'Copy the signing secret now — it is shown only once.'];
    }

    public function updateHook(Request $request, int $id)
    {
        abort_unless(DB::table('webhooks')->where('id', $id)->exists(), 404);
        DB::table('webhooks')->where('id', $id)->update($this->hookData($request) + ['failures' => 0, 'updated_at' => now()]);

        return ['ok' => true];
    }

    public function deleteHook(int $id)
    {
        DB::table('webhooks')->where('id', $id)->delete();

        return response()->noContent();
    }

    public function testHook(int $id, Webhooks $webhooks)
    {
        $hook = DB::table('webhooks')->find($id);
        abort_unless($hook, 404);
        $ok = $webhooks->send($hook, 'lead.created', ['test' => true, 'lead' => ['id' => 0, 'name' => 'Test Lead', 'source' => 'website']]);
        $status = DB::table('webhooks')->where('id', $id)->value('last_status');

        return ['ok' => $ok, 'status' => $status, 'message' => $ok ? 'Delivered (HTTP '.$status.')' : 'Not delivered'.($status ? ' (HTTP '.$status.')' : ' — could not connect')];
    }
}
