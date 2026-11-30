<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Mackenzie Bonds: client-portal accounts may use only the portal API, sign-in/out and their own notifications —
 * never a staff endpoint, whatever that endpoint's own checks say (defence in depth).
 */
class PortalClientsOnly
{
    private const ALLOWED = ['api/v1/client/*', 'api/v1/portal/*', 'api/v1/auth/me', 'api/v1/auth/logout', 'api/v1/auth/password',
        'api/v1/auth/two-factor/*', 'api/v1/auth/login-history', 'api/v1/notifications*', 'api/v1/branding'];

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user('sanctum');
        if ($user && method_exists($user, 'isPortalClient') && $user->isPortalClient() && ! $request->is(...self::ALLOWED)) {
            abort(403, 'This is a client portal account.');
        }

        return $next($request);
    }
}
