<?php

namespace App\Platform\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/** A message shown at the top of agencies' workspaces (made in the console). */
class Announcement extends Model
{
    protected $connection = 'central';

    protected $table = 'platform_announcements';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['audience' => 'array', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'is_active' => 'boolean'];
    }

    /** Agencies an audience reaches: {"plans":["growth"],"statuses":["trialing"]}; an empty list means all of them. */
    public static function tenants(?array $audience): Builder
    {
        $plans = $audience['plans'] ?? [];
        $statuses = $audience['statuses'] ?? [];

        return Tenant::query()->whereIn('status', $statuses ?: Tenant::OPEN)
            ->when($plans, fn ($q) => $q->whereHas('plan', fn ($p) => $p->whereIn('key', $plans)));
    }

    public function state(): string
    {
        return match (true) {
            ! $this->is_active => 'off',
            $this->starts_at && $this->starts_at->isFuture() => 'scheduled',
            $this->ends_at && $this->ends_at->isPast() => 'ended',
            default => 'live',
        };
    }

    /** Live messages for one agency (for the page shell). */
    public static function forTenant(Tenant $t): array
    {
        try {
            return static::where('is_active', true)->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->latest('id')->limit(5)->get()
                ->filter(fn ($a) => (! ($a->audience['plans'] ?? []) || in_array($t->plan?->key, $a->audience['plans'], true))
                    && (! ($a->audience['statuses'] ?? []) || in_array($t->status, $a->audience['statuses'], true)))
                ->map->only(['id', 'title', 'body', 'tone', 'link_url', 'link_text'])->values()->all();
        } catch (Throwable $e) {
            report($e); // never in the way of the workspace itself

            return [];
        }
    }
}
