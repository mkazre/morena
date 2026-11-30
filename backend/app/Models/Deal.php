<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Deal extends Model
{
    use \App\Models\Concerns\BondDeal; // Mackenzie Bonds: loan amounts, banks, the client application
    use \App\Models\Concerns\Audited;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'sale_value' => 'decimal:2',
            'commission_rate_percent' => 'float',
            'co_listing_split_percent' => 'decimal:2',
            'bond_required' => 'boolean',
            'expected_close_date' => 'date',
            'closed_at' => 'datetime',
            'registration_date' => \App\Casts\DateOnly::class,
        ];
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(PipelineStage::class, 'pipeline_stage_id');
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function listingAgent(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'listing_agent_id');
    }

    public function sellingAgent(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'selling_agent_id');
    }

    public function referralAgent(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'referral_agent_id');
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_user_id');
    }

    public function stageHistory(): HasMany
    {
        return $this->hasMany(DealStageHistory::class);
    }

    public function activity(): HasMany
    {
        return $this->hasMany(DealActivityLog::class)->latest('created_at');
    }

    public function commission(): HasOne
    {
        return $this->hasOne(Commission::class);
    }

    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'linked_model');
    }

    public function commissionRules(): HasMany
    {
        return $this->hasMany(DealCommissionRule::class);
    }

    /** The custom commission rule in force: the one for the furthest stage this deal has reached (null = normal rate). */
    public function activeCommissionRule(): ?DealCommissionRule
    {
        $current = $this->stage?->position ?? PipelineStage::whereKey($this->pipeline_stage_id)->value('position');
        if ($current === null) {
            return null;
        }

        return $this->commissionRules()->with('stage')->get()
            ->filter(fn ($r) => $r->stage && $r->stage->position <= $current)
            ->sortByDesc(fn ($r) => $r->stage->position)->first();
    }

    /** Commission % of the selling price agreed on this deal (default rate from Commission Settings if not set). */
    public function rate(): float
    {
        return $this->commission_rate_percent ?? CommissionSetting::current()->base_rate_percent;
    }

    /** Search by property, buyer / seller name or ID / registration number. */
    public function scopeSearch(Builder $q, string $term): Builder
    {
        $like = '%'.$term.'%';
        $digits = preg_replace('/\D/', '', $term);

        return $q->where(fn ($w) => $w->where('property_title', 'like', $like)
            ->orWhere('buyer_name', 'like', $like)->orWhere('seller_name', 'like', $like)
            ->orWhere('buyer_id_number', 'like', $like)->orWhere('seller_id_number', 'like', $like)
            ->when(strlen($digits) >= 6 && $digits !== $term, fn ($d) => $d->orWhere('buyer_id_number', 'like', '%'.$digits.'%')->orWhere('seller_id_number', 'like', '%'.$digits.'%'))
            ->orWhereHas('sellingAgent.user', fn ($u) => $u->where('name', 'like', $like))
            ->orWhereHas('listingAgent.user', fn ($u) => $u->where('name', 'like', $like)));
    }

    /** The agent a deal is attributed to: selling agent, else listing agent. */
    public function primaryAgent(): ?Staff
    {
        return $this->sellingAgent ?? $this->listingAgent;
    }

    public function scopeForAgent(Builder $q, int $staffId): Builder
    {
        return $q->where(fn ($w) => $w->where('listing_agent_id', $staffId)->orWhere('selling_agent_id', $staffId));
    }

    public function scopeForBranch(Builder $q, int $branchId): Builder
    {
        return $q->where('branch_id', $branchId);
    }

    public function daysInStage(): int
    {
        $entered = $this->stageHistory->whereNull('exited_at')->sortByDesc('entered_at')->first()?->entered_at
            ?? $this->updated_at;

        return (int) $entered->diffInDays(now());
    }

    public function auditLabel(): string
    {
        return 'Deal '.$this->property_title;
    }
}
