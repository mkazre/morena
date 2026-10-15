<?php

namespace App\Models;

use App\Casts\DateOnly;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** A person or company in the company client database. */
class Client extends Model
{
    use \App\Models\Concerns\Audited;

    protected $guarded = ['id'];

    public const GROUPS = ['buyer' => 'Buyers', 'seller' => 'Sellers', 'investor' => 'Investors', 'landlord' => 'Landlords', 'tenant' => 'Tenants', 'prospect' => 'Prospects / enquiries'];

    public const SOURCES = ['deal' => 'From a deal', 'lead' => 'From a lead', 'property24' => 'Property24 enquiry', 'import' => 'Imported', 'manual' => 'Added by the office'];

    protected static function booted(): void
    {
        static::creating(function (self $c) {
            $c->optout_token ??= Str::random(32);
            $c->groups ??= [];
            $c->is_active ??= true;
            $c->marketing_consent ??= false;
            $c->source ??= 'manual';
        });
        static::saving(function (self $c) {
            $c->phone_digits = $c->phone ? (\App\Services\ClientBook::digits($c->phone) ?: null) : null;
        });
    }

    protected function casts(): array
    {
        return [
            'groups' => 'array', 'date_of_birth' => DateOnly::class, 'marketing_consent' => 'boolean', 'is_active' => 'boolean',
            'consent_recorded_at' => 'datetime', 'opted_out_at' => 'datetime', 'last_contacted_at' => 'datetime',
        ];
    }

    public function properties(): HasMany
    {
        return $this->hasMany(ClientProperty::class)->orderByDesc('registered_on');
    }

    public function firstName(): string
    {
        return $this->type === 'individual' ? (strtok(trim($this->name), ' ') ?: $this->name) : $this->name;
    }

    public function addGroup(string $group): void
    {
        $groups = $this->groups ?? [];
        if (! in_array($group, $groups, true)) {
            $groups[] = $group;
            $this->groups = $groups;
        }
    }

    /**
     * May we send marketing (group mailings, birthday / anniversary messages)? POPIA s69: with consent, or to
     * our own customers for similar services — always with an opt-out — and never after they opted out.
     */
    public function canMarket(): bool
    {
        return $this->is_active && ! $this->opted_out_at && $this->email
            && ($this->marketing_consent || $this->isCustomer());
    }

    public function isCustomer(): bool
    {
        return $this->relationLoaded('properties') ? $this->properties->isNotEmpty() : $this->properties()->exists();
    }

    public function scopeMarketable(Builder $q): Builder
    {
        return $q->where('is_active', true)->whereNull('opted_out_at')->whereNotNull('email')->where('email', '!=', '')
            ->where(fn ($w) => $w->where('marketing_consent', true)->orWhereHas('properties'));
    }

    public function scopeInGroup(Builder $q, string $group): Builder
    {
        return $q->where('groups', 'like', '%"'.$group.'"%');
    }

    public function optOutUrl(): string
    {
        return url('/optout/'.$this->optout_token);
    }

    public function auditLabel(): string
    {
        return 'Client '.$this->name;
    }
}
