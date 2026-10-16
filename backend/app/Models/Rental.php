<?php

namespace App\Models;

use App\Casts\DateOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** One rental: from landlord mandate and tenant application through the lease to move-out. Separate from sales deals. */
class Rental extends Model
{
    use Concerns\Audited;

    protected $guarded = ['id'];

    public const LOST_REASONS = ['tenant_declined' => 'Tenant declined / withdrew', 'failed_vetting' => 'Failed vetting', 'landlord_withdrew' => 'Landlord withdrew mandate',
        'let_elsewhere' => 'Let by someone else', 'other' => 'Other'];

    protected static function booted(): void
    {
        static::created(fn (self $r) => $r->reference ?? $r->updateQuietly(['reference' => 'RNT-'.str_pad((string) $r->id, 5, '0', STR_PAD_LEFT)]));
    }

    protected function casts(): array
    {
        return ['lease_start' => DateOnly::class, 'lease_end' => DateOnly::class, 'stage_entered_at' => 'datetime',
            'monthly_rent' => 'float', 'deposit' => 'float', 'letting_fee_value' => 'float', 'management_fee_percent' => 'float',
            'escalation_percent' => 'float', 'fees_vatable' => 'boolean', 'letting_fee_charged' => 'boolean', 'letting_fee_taken' => 'float'];
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(RentalStage::class, 'rental_stage_id');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'agent_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }

    public function stageHistory(): HasMany
    {
        return $this->hasMany(RentalStageHistory::class)->orderBy('entered_at');
    }

    public function activity(): HasMany
    {
        return $this->hasMany(RentalActivity::class)->latest('created_at')->latest('id');
    }

    public function charges(): HasMany
    {
        return $this->hasMany(RentalCharge::class);
    }

    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'linked_model');
    }

    public function scopeSearch($q, ?string $term)
    {
        if (! $term) {
            return $q;
        }

        return $q->where(fn ($w) => $w->where('property_address', 'like', "%$term%")->orWhere('reference', 'like', "%$term%")
            ->orWhere('tenant_name', 'like', "%$term%")->orWhere('landlord_name', 'like', "%$term%")
            ->orWhere('tenant_phone', 'like', "%$term%")->orWhere('landlord_phone', 'like', "%$term%"));
    }

    /** Letting (placement) fee excl. VAT. */
    public function lettingFee(): float
    {
        $months = $this->lease_start && $this->lease_end ? max(1, (int) round($this->lease_start->diffInMonths($this->lease_end->addDay()))) : 12;

        return round(match ($this->letting_fee_type) {
            'percent' => $this->monthly_rent * $months * $this->letting_fee_value / 100,
            'months' => $this->monthly_rent * $this->letting_fee_value,
            default => $this->letting_fee_value,
        }, 2);
    }

    public function title(): string
    {
        return trim(($this->unit ? $this->unit.', ' : '').$this->property_address);
    }

    public function auditLabel(): string
    {
        return 'Rental '.$this->reference.' '.$this->title();
    }
}
