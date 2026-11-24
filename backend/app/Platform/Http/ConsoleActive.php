<?php

namespace App\Platform\Http;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Someone whose console access was removed is signed out on their next request; console answers are never cached. */
class ConsoleActive
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::guard('platform')->user()?->is_active) {
            Auth::guard('platform')->logout();
            $request->session()->invalidate();

            return response()->json(['message' => 'Please sign in.'], 401);
        }
        // auth:platform made our staff the app's current user. Code that runs inside an agency must never take them for one
        // of the agency's own people (audit logs, created_by …): the console asks for the platform guard by name instead.
        Auth::shouldUse('web');
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
