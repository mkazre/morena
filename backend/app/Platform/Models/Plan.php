<?php

namespace App\Platform\Models;

use Illuminate\Database\Eloquent\Model;

/** A package: which modules, how much of each limit, and the price (cents, incl. VAT). */
class Plan extends Model
{
    protected $connection = 'central';

    protected $guarded = ['id'];

    public const LIMITS = [
        'users' => 'Users', 'branches' => 'Branches', 'listings' => 'Active listings', 'storage_gb' => 'Storage (GB)',
        'insight_reports' => 'Insight reports a month',
    ];

    /** Starting packages (php artisan plans:seed). Prices in rand incl. VAT; annual = 10 months. */
    public const DEFAULTS = [
        ['key' => 'starter', 'name' => 'Starter', 'tagline' => 'For small agencies getting organised', 'price' => 1499, 'sort' => 1,
            'modules' => ['sales', 'clients', 'documents', 'cards', 'mobile'],
            'limits' => ['users' => 5, 'branches' => 1, 'listings' => 50, 'storage_gb' => 10, 'insight_reports' => 10]],
        ['key' => 'growth', 'name' => 'Growth', 'tagline' => 'Sales, rentals and people in one place', 'price' => 3999, 'sort' => 2, 'featured' => true,
            'modules' => ['sales', 'clients', 'documents', 'cards', 'mobile', 'rentals', 'inspections', 'training', 'hr', 'insights', 'ai'],
            'limits' => ['users' => 20, 'branches' => 3, 'listings' => 300, 'storage_gb' => 50, 'insight_reports' => 100]],
        ['key' => 'pro', 'name' => 'Pro', 'tagline' => 'Everything, including trust accounting and payroll', 'price' => 8999, 'sort' => 3,
            'modules' => ['sales', 'clients', 'documents', 'cards', 'mobile', 'rentals', 'inspections', 'training', 'hr', 'insights', 'ai',
                'trust', 'accounting', 'payroll', 'automation', 'api'],
            'limits' => ['users' => 75, 'branches' => 10, 'listings' => null, 'storage_gb' => 200, 'insight_reports' => 500]],
        ['key' => 'enterprise', 'name' => 'Enterprise', 'tagline' => 'Groups and franchises — talk to us', 'price' => 0, 'sort' => 4, 'public' => false,
            'modules' => ['*'], 'limits' => ['users' => null, 'branches' => null, 'listings' => null, 'storage_gb' => 1000, 'insight_reports' => null]],
    ];

    protected function casts(): array
    {
        return ['modules' => 'array', 'limits' => 'array', 'is_public' => 'boolean', 'is_featured' => 'boolean'];
    }

    public function hasModule(string $module): bool
    {
        return in_array('*', $this->modules ?? [], true) || in_array($module, $this->modules ?? [], true);
    }

    public function price(string $cycle): int
    {
        return $cycle === 'annual' ? $this->price_annual : $this->price_monthly;
    }

    public function toPublic(): array
    {
        $mods = config('modules');

        return ['key' => $this->key, 'name' => $this->name, 'tagline' => $this->tagline, 'featured' => $this->is_featured,
            'price_monthly' => $this->price_monthly / 100, 'price_annual' => $this->price_annual / 100, 'trial_days' => $this->trial_days,
            'limits' => $this->limits,
            'modules' => collect($mods)->filter(fn ($m, $k) => ($m['always'] ?? false) || $this->hasModule($k))->map(fn ($m, $k) => ['key' => $k, 'label' => $m['label']])->values()];
    }

    public static function seedDefaults(): void
    {
        foreach (self::DEFAULTS as $p) {
            static::updateOrCreate(['key' => $p['key']], ['name' => $p['name'], 'tagline' => $p['tagline'], 'price_monthly' => $p['price'] * 100,
                'price_annual' => $p['price'] * 1000, 'modules' => $p['modules'], 'limits' => $p['limits'], 'sort' => $p['sort'],
                'is_public' => $p['public'] ?? true, 'is_featured' => $p['featured'] ?? false]);
        }
    }
}
