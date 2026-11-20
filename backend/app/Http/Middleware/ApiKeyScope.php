<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * API keys (Settings → Developers) are limited: read-only keys can't change anything, and no key can manage keys,
 * webhooks, users, billing or sign-in. Phone-app tokens and browser sessions are not affected.
 */
class ApiKeyScope
{
    public const NEVER = ['api/v1/developer*', 'api/v1/auth/*', 'api/v1/billing*', 'api/v1/users*', 'api/v1/settings*', 'api/v1/me/*', 'api/v1/popia*'];

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();
        if ($token instanceof PersonalAccessToken && str_starts_with((string) $token->name, 'API: ')) {
            if ($request->is(...self::NEVER)) {
                return response()->json(['message' => 'API keys can’t be used for this. Sign in to the web app instead.'], 403);
            }
            if (! $request->isMethodSafe() && ! $token->can('api:write')) {
                return response()->json(['message' => 'This API key is read-only.'], 403);
            }
        }

        return $next($request);
    }
}
