<?php

namespace App\Platform\Http;

use App\Platform\Models\Tenant;
use App\Platform\Tenancy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs first on every request (platform mode only):
 *  - {slug}.CENTRAL_DOMAIN → switch to that agency (or explain why its workspace isn't available);
 *  - CENTRAL_DOMAIN / www → the central site: only platform routes, never an agency's data;
 *  - any other host → not found.
 */
class IdentifyTenant
{
    /** Agency-only areas: never answered on the central domain (the site, its API and the console are). */
    public const TENANT_ONLY = ['api/v1', 'api/v1/*', 'branding/*', 'card/*', 'u/*', 'calendar/*', 'insights/*', 'media/*', 'optout*', 'showday/*', 'track/*', 'platform-sso', 'auth/*'];

    public function __construct(private Tenancy $tenancy) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! Tenancy::enabled()) {
            return $next($request);
        }
        \App\Platform\PlatformSettings::apply();
        $host = strtolower($request->getHost());
        $domain = strtolower(config('platform.central_domain'));

        if ($host === $domain || $host === 'www.'.$domain || in_array($host, config('platform.central_hosts'), true)) {
            $this->tenancy->end();
            config(['session.connection' => 'central', 'cache.stores.database.connection' => 'central', 'cache.stores.database.lock_connection' => 'central']);
            if ($request->is(...self::TENANT_ONLY)) {
                return $this->refuse($request, 404, 'Not here', 'Sign in at your agency’s own address, e.g. youragency.'.$domain.'.');
            }

            return $next($request);
        }

        $slug = str_ends_with($host, '.'.$domain) ? substr($host, 0, -strlen('.'.$domain)) : null;
        $tenant = $slug && ! str_contains($slug, '.') ? Tenant::where('slug', $slug)->first() : null;
        if (! $tenant) {
            return $this->refuse($request, 404, 'Workspace not found', 'There is no workspace at '.$host.'. Check the address, or find your workspace at https://'.$domain.'.');
        }
        if ($tenant->status === 'provisioning') {
            return $this->refuse($request, 503, 'Almost ready', 'This workspace is still being set up. Try again in a minute.');
        }
        if (! $tenant->isOpen()) {
            $invoice = $tenant->status === 'locked' ? app(\App\Platform\Billing\Billing::class)->openInvoice($tenant) : null;
            if ($invoice) {
                return $this->refuse($request, 403, 'Workspace locked', 'This workspace is locked because invoice '.$invoice->number.' is unpaid. Your data is safe — pay now and it opens immediately.',
                    app(\App\Platform\Billing\Billing::class)->payLink($invoice), 'Pay R '.number_format($invoice->total_cents / 100, 2, '.', ' '));
            }

            return $this->refuse($request, 403, 'Workspace closed', 'This workspace is not available. The account owner can contact us at https://'.$domain.'.');
        }

        $this->tenancy->initialize($tenant);
        $request->attributes->set('tenant', $tenant);

        return $next($request);
    }

    private function refuse(Request $request, int $status, string $title, string $message, ?string $actionUrl = null, ?string $actionText = null): Response
    {
        if ($request->is('api/*') || $request->expectsJson()) {
            return response()->json(['message' => $message] + ($actionUrl ? ['pay_url' => $actionUrl] : []), $status);
        }

        return response()->view('platform.notice', compact('title', 'message', 'actionUrl', 'actionText'), $status);
    }
}
