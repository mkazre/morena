<?php

namespace App\Platform\Http;

use App\Platform\Entitlements;
use App\Platform\Tenancy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every API request in an agency workspace: is that module in the plan, and may the agency make changes
 * (a suspended account is read-only, apart from paying, signing in and exporting its data)?
 */
class PlanGate
{
    /** Always allowed, whatever the account status (path after api/v1/). */
    public const OPEN = ['auth/*', 'me', 'me/*', 'branding', 'billing', 'billing/*', 'notifications*', 'archive/export*'];

    public function __construct(private Entitlements $ent, private Tenancy $tenancy) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenant = Tenancy::enabled() ? $this->tenancy->current() : null;
        if (! $tenant || ! $request->is('api/v1/*')) {
            return $next($request);
        }
        $path = substr($request->path(), strlen('api/v1/'));

        $book = (string) $request->header('X-Book', $request->query('book', ''));
        $module = $this->moduleFor($path, $book);
        // The rental agency's books are accounting too: they need both modules (trust books stand alone).
        $needs = $module === 'rentals' && str_starts_with($path, 'finance') ? ['accounting', 'rentals'] : array_filter([$module]);
        foreach ($needs as $module) {
            if (! $this->ent->allows($module)) {
                return response()->json(['message' => config("modules.$module.label").' is not in your plan. Upgrade in Settings → Billing to use it.',
                    'module' => $module, 'upgrade' => true], 403);
            }
        }

        if ($tenant->status === 'suspended' && ! $request->isMethodSafe() && ! $this->open($path)) {
            return response()->json(['message' => 'Your account is paused because a payment is overdue, so changes can’t be saved. An administrator can pay in Settings → Billing — everything is unlocked at once.',
                'suspended' => true], 402);
        }

        if ($request->allFiles() && ($limit = $this->ent->limit('storage_gb')) !== null && $this->ent->usage('storage_gb') >= $limit) {
            return response()->json(['message' => "Your plan's {$limit} GB of storage is full. Delete old files or add storage in Settings → Billing.",
                'limit' => 'storage_gb', 'upgrade' => true], 402);
        }

        return $next($request);
    }

    private function open(string $path): bool
    {
        foreach (self::OPEN as $p) {
            if (\Illuminate\Support\Str::is($p, $path)) {
                return true;
            }
        }

        return false;
    }

    /** Longest matching API prefix wins ("finance/payroll" before "finance"); finance in other books needs that module. */
    public function moduleFor(string $path, string $book = ''): ?string
    {
        $best = null;
        $len = 0;
        foreach (config('modules') as $key => $m) {
            foreach ($m['api'] ?? [] as $prefix) {
                if (($path === $prefix || str_starts_with($path, $prefix.'/')) && strlen($prefix) > $len) {
                    [$best, $len] = [$key, strlen($prefix)];
                }
            }
        }
        if ($best === 'accounting' && $book !== '' && $book !== 'sales') {
            foreach (config('modules') as $key => $m) {
                if (in_array($book, $m['book'] ?? [], true)) {
                    return $key;
                }
            }
        }

        return $best;
    }
}
