<?php

namespace App\Platform\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** An agency on the platform: {slug}.CENTRAL_DOMAIN with its own database and file folder. */
class Tenant extends Model
{
    use HasUlids, SoftDeletes;

    protected $connection = 'central';

    protected $guarded = ['id'];

    protected $hidden = ['payfast_token'];

    /** Statuses in which people can sign in (suspended = read-only, enforced in phase 6 billing). */
    public const OPEN = ['trialing', 'active', 'past_due', 'suspended'];

    protected function casts(): array
    {
        return ['data' => 'array', 'addons' => 'array', 'usage' => 'array', 'trial_ends_at' => 'datetime', 'provisioned_at' => 'datetime',
            'tags' => 'array', 'payfast_token' => 'encrypted', 'current_period_end' => 'datetime', 'next_billing_at' => 'datetime', 'past_due_since' => 'datetime', 'cancel_at_period_end' => 'datetime'];
    }

    public function plan()
    {
        return $this->belongsTo(Plan::class);
    }

    public function manager()
    {
        return $this->belongsTo(PlatformUser::class, 'account_manager_id');
    }

    /** Price per billing period in cents, incl. VAT: their own price if they have one, else the package's. */
    public function priceCents(): int
    {
        return $this->custom_price_cents ?? ($this->plan?->price($this->billing_cycle) ?? 0);
    }

    /** What this agency is worth per month, with add-ons, in cents. */
    public function monthlyCents(): float
    {
        $base = $this->billing_cycle === 'annual' ? $this->priceCents() / 12 : $this->priceCents();
        $addons = collect($this->addons ?? [])->map(fn ($q, $k) => $q * (\App\Platform\Billing\Billing::ADDON_PRICES[$k] ?? 0) * 100)->sum();

        return $base + $addons;
    }

    public function events()
    {
        return $this->hasMany(TenantEvent::class);
    }

    public function log(string $type, ?string $message = null, array $data = []): TenantEvent
    {
        return $this->events()->create(['type' => $type, 'message' => $message, 'data' => $data ?: null]);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function host(): string
    {
        return $this->slug.'.'.config('platform.central_domain');
    }

    public function url(string $path = '/'): string
    {
        return \App\Platform\Tenancy::link($this->host(), $path);
    }

    public function filesFolder(): string
    {
        return str_replace('{id}', strtolower($this->id), config('platform.files_folder'));
    }

    /** "acme-homes" → database "morenau6r4c3_t_acme_homes" (MySQL names: letters, digits, underscore; max 64). */
    public static function databaseFor(string $slug): string
    {
        $name = str_replace('{slug}', str_replace('-', '_', $slug), config('platform.databases.name'));

        return substr(config('platform.databases.prefix').$name, 0, 64);
    }

    /** null when the slug is usable, else the reason. */
    public static function slugProblem(string $slug): ?string
    {
        if (! preg_match('/^[a-z0-9](?:[a-z0-9-]{1,38}[a-z0-9])$/', $slug) || str_contains($slug, '--')) {
            return 'Use 3–40 lowercase letters, numbers and single hyphens (not at the start or end).';
        }
        if (in_array($slug, config('platform.reserved_slugs'), true)) {
            return 'That address is reserved.';
        }
        if (static::withTrashed()->where('slug', $slug)->exists()) {
            return 'That address is taken.';
        }

        return null;
    }
}
