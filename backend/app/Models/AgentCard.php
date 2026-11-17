<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** A staff member's public digital business card (/card/{slug}). Empty fields fall back to the staff/user record. */
class AgentCard extends Model
{
    use \App\Models\Concerns\Audited;

    protected $guarded = ['id'];

    public const THEMES = ['classic' => 'Classic maroon', 'midnight' => 'Midnight', 'pearl' => 'Pearl (light)', 'emerald' => 'Emerald'];

    public const SOCIALS = ['linkedin' => 'LinkedIn', 'facebook' => 'Facebook', 'instagram' => 'Instagram', 'tiktok' => 'TikTok', 'x' => 'X (Twitter)', 'youtube' => 'YouTube'];

    public const EVENTS = ['view', 'save', 'call', 'whatsapp', 'email', 'share', 'website', 'social', 'listing', 'lead', 'qr'];

    protected function casts(): array
    {
        return ['published' => 'boolean', 'show_listings' => 'boolean', 'socials' => 'array', 'languages' => 'array',
            'areas' => 'array', 'specialities' => 'array', 'testimonials' => 'array'];
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function stats(): HasMany
    {
        return $this->hasMany(AgentCardStat::class);
    }

    /** The staff member's card, created with sensible defaults the first time it is opened. */
    public static function forStaff(Staff $staff): self
    {
        $card = static::firstOrCreate(['staff_id' => $staff->id], ['slug' => static::uniqueSlug($staff->user?->name ?? 'agent')]);

        return $card->wasRecentlyCreated ? $card->fresh() : $card; // load the column defaults (published, theme…)
    }

    public static function uniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name) ?: 'agent';
        $slug = $base;
        for ($i = 2; static::where('slug', $slug)->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }

    public function url(): string
    {
        return url('/card/'.$this->slug);
    }

    /** The card shows the person's profile picture (one photo per person, set here or on their staff profile). */
    protected function photoPath(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::get(fn () => $this->staff?->user?->photo_path);
    }

    public function photoUrl(): ?string
    {
        return $this->photo_path ? url('/card/'.$this->slug.'/photo').'?v='.substr(md5($this->photo_path), 0, 8) : null;
    }

    /** True when the card can be shown to the public. */
    public function isLive(): bool
    {
        return $this->published && $this->staff && $this->staff->status !== 'terminated' && $this->staff->user?->status !== 'suspended';
    }

    /** What the card shows: card fields, falling back to the user / staff record and the company. */
    public function resolved(): array
    {
        $user = $this->staff?->user;
        $s = Setting::current();
        $phone = $this->phone ?: $user?->phone;

        return [
            'name' => $user?->name ?? 'Agent',
            'first_name' => Str::before($user?->name ?? 'Agent', ' '),
            'initials' => $user?->initials() ?? 'A',
            'job_title' => $this->job_title ?: ($this->staff?->role_title ?: 'Property Practitioner'),
            'company' => $s->company_name ?: 'Morena Properties',
            'branch' => $this->staff?->branch?->name,
            'headline' => $this->headline,
            'bio' => $this->bio,
            'phone' => $phone,
            'whatsapp' => $this->whatsapp ?: $phone,
            'email' => $this->email ?: $user?->email,
            'office_phone' => $this->office_phone ?: $s->company_phone,
            'website' => $this->website ?: $s->company_website,
            'company_email' => $s->company_email,
            'company_address' => $s->company_address,
            'ppra_number' => preg_replace('/^FFC[\s:#-]*/i', '', (string) ($this->ppra_number ?: ($this->staff?->ffc_number ?: $this->staff?->certification?->ffc_number))) ?: null,
            'socials' => collect($this->socials ?? [])->only(array_keys(self::SOCIALS))->filter()->all(),
            'languages' => array_values(array_filter($this->languages ?? [])),
            'areas' => array_values(array_filter($this->areas ?? [])),
            'specialities' => array_values(array_filter($this->specialities ?? [])),
            'testimonials' => array_values(array_filter($this->testimonials ?? [], fn ($t) => trim($t['text'] ?? '') !== '')),
            'video_url' => $this->video_url,
            'photo_url' => $this->photoUrl(),
            'theme' => array_key_exists($this->theme, self::THEMES) ? $this->theme : 'classic',
            'accent' => $this->accent,
            'whatsapp_greeting' => $this->whatsapp_greeting,
        ];
    }

    /** Count a visit / tap (one row per card, day and kind). */
    public function track(string $event): void
    {
        if (! in_array($event, self::EVENTS, true)) {
            return;
        }
        $key = ['agent_card_id' => $this->id, 'day' => now()->toDateString(), 'event' => $event];
        $updated = DB::table('agent_card_stats')->where($key)->increment('count');
        if (! $updated) {
            try {
                DB::table('agent_card_stats')->insert($key + ['count' => 1]);
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                DB::table('agent_card_stats')->where($key)->increment('count');
            }
        }
    }

    /** Totals per event over the last $days days, plus a daily views series for the sparkline. */
    public function summary(int $days = 30): array
    {
        $from = now()->subDays($days - 1)->toDateString();
        $rows = DB::table('agent_card_stats')->where('agent_card_id', $this->id)->where('day', '>=', $from)->get();
        $totals = array_fill_keys(self::EVENTS, 0);
        foreach ($rows as $r) {
            $totals[$r->event] = ($totals[$r->event] ?? 0) + $r->count;
        }
        $views = $rows->where('event', 'view')->mapWithKeys(fn ($r) => [substr((string) $r->day, 0, 10) => $r->count]);
        $series = [];
        for ($d = 0; $d < $days; $d++) {
            $day = now()->subDays($days - 1 - $d)->toDateString();
            $series[] = ['day' => $day, 'views' => (int) ($views[$day] ?? 0)];
        }
        $allTime = (int) DB::table('agent_card_stats')->where('agent_card_id', $this->id)->where('event', 'view')->sum('count');
        $leadsAll = Lead::where('assigned_agent_id', $this->staff_id)->where('source', 'business_card')->count();

        return ['days' => $days, 'totals' => $totals, 'series' => $series, 'views_all_time' => $allTime, 'leads_all_time' => $leadsAll,
            'taps' => $totals['call'] + $totals['whatsapp'] + $totals['email'],
            'conversion' => $totals['view'] ? round(($totals['lead'] + $totals['save']) / $totals['view'] * 100, 1) : null];
    }

    public function auditLabel(): string
    {
        return 'Business card '.$this->slug;
    }
}
