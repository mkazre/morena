<?php

namespace App\Platform\Http;

use App\Platform\Tenancy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Platform routes (sign-up, payments, console) answer only on the central domain, never inside an agency. */
class CentralOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if(! Tenancy::enabled() || app(Tenancy::class)->active(), 404);

        return $next($request);
    }
}
