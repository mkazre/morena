<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The mobile app registers the phone for push notifications (and forgets it on sign-out). */
class PushTokenController extends Controller
{
    public function store(Request $request)
    {
        $d = $request->validate(['token' => ['required', 'string', 'max:200', 'regex:/^Expo(nent)?PushToken\[[^\]]+\]$/'],
            'platform' => ['nullable', 'string', 'max:20'], 'device' => ['nullable', 'string', 'max:120']]);
        // A phone belongs to whoever signed in on it last.
        DB::table('push_tokens')->updateOrInsert(['token' => $d['token']], ['user_id' => $request->user()->id, 'platform' => $d['platform'] ?? null,
            'device' => $d['device'] ?? null, 'last_used_at' => now(), 'updated_at' => now(), 'created_at' => now()]);

        return response()->noContent();
    }

    public function destroy(Request $request)
    {
        DB::table('push_tokens')->where('user_id', $request->user()->id)->when($request->input('token'), fn ($q, $t) => $q->where('token', $t))->delete();

        return response()->noContent();
    }
}
