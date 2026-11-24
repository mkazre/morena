<?php

namespace App\Platform;

use App\Models\Branch;
use App\Models\Listing;
use App\Models\User;
use App\Platform\Models\Plan;
use App\Platform\Models\Tenant;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * What the current agency's plan allows: modules and limits (plan + add-ons), and how much is used.
 * On the single-company CRM (platform off) everything is allowed and nothing is limited.
 */
class Entitlements
{
    public function __construct(private Tenancy $tenancy) {}

    public function tenant(): ?Tenant
    {
        return Tenancy::enabled() ? $this->tenancy->current() : null;
    }

    public function plan(): ?Plan
    {
        return $this->tenant()?->plan;
    }

    public function allows(string $module): bool
    {
        $tenant = $this->tenant();
        if (! $tenant || (config("modules.$module.always") ?? false)) {
            return true;
        }
        $plan = $tenant->plan;

        return ! $plan || $plan->hasModule($module); // no plan yet (being set up) → not blocked
    }

    /** Limit incl. add-ons; null = unlimited. */
    public function limit(string $key): ?int
    {
        $tenant = $this->tenant();
        if (! $tenant || ! $tenant->plan) {
            return null;
        }
        $base = $tenant->plan->limits[$key] ?? null;

        return $base === null ? null : $base + (int) ($tenant->addons[$key] ?? 0);
    }

    public function usage(string $key): int
    {
        return match ($key) {
            'users' => User::where('status', '!=', 'suspended')->whereDoesntHave('roles', fn ($q) => $q->whereIn('name', ['landlord', 'tenant']))->count(),
            'branches' => Branch::count(),
            'listings' => Listing::whereIn('status', ['active', 'under_offer'])->count(),
            'storage_gb' => (int) ceil(($this->tenant()?->usage['storage_bytes'] ?? 0) / 1024 ** 3),
            'insight_reports' => \App\Models\Insights\Report::where('created_at', '>=', now()->startOfMonth())->count(),
            default => 0,
        };
    }

    /** Stops the request with 402 (and an upgrade message) when adding $adding more would go over the limit. */
    public function ensure(string $key, int $adding = 1): void
    {
        $limit = $this->limit($key);
        if ($limit === null) {
            return;
        }
        $used = $this->usage($key);
        if ($used + $adding > $limit) {
            $label = strtolower(Plan::LIMITS[$key] ?? $key);
            throw new HttpResponseException(response()->json([
                'message' => "Your {$this->plan()->name} plan includes {$limit} {$label} and you have {$used}. Upgrade your plan or add more in Settings → Billing.",
                'limit' => $key, 'allowed' => $limit, 'used' => $used, 'upgrade' => true,
            ], 402));
        }
    }

    /** Sidebar keys to hide for modules the plan doesn't include. */
    public function hiddenNav(): array
    {
        if (! $this->tenant()) {
            return [];
        }
        $hide = [];
        $prefixes = [];
        $except = [];
        foreach (config('modules') as $key => $m) {
            if ($this->allows($key)) {
                $except = array_merge($except, $m['nav'] ?? []);

                continue;
            }
            $hide = array_merge($hide, $m['nav'] ?? []);
            $prefixes = array_merge($prefixes, $m['nav_prefix'] ?? []);
            $except = array_merge($except, $m['nav_except'] ?? []);
        }

        return ['keys' => array_values(array_unique(array_diff($hide, $except))), 'prefixes' => array_values(array_unique($prefixes)),
            'except' => array_values(array_unique($except))];
    }

    /** For the page shell and the Billing page. */
    public function summary(): ?array
    {
        $tenant = $this->tenant();
        if (! $tenant) {
            return null;
        }
        $plan = $tenant->plan;

        return [
            'plan' => $plan?->name, 'plan_key' => $plan?->key, 'status' => $tenant->status, 'billing_cycle' => $tenant->billing_cycle,
            'trial_ends_at' => $tenant->trial_ends_at?->toIso8601String(),
            'modules' => collect(config('modules'))->keys()->filter(fn ($k) => $this->allows($k))->values(),
            'limits' => collect(Plan::LIMITS)->map(fn ($label, $k) => ['label' => $label, 'limit' => $this->limit($k), 'used' => $this->usage($k)]),
            'hidden_nav' => $this->hiddenNav(),
            'announcements' => Models\Announcement::forTenant($tenant),
        ];
    }
}
