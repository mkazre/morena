<?php

namespace App\Models\Concerns;

use App\Models\Application;
use App\Models\Bank;
use App\Models\BankSubmission;
use App\Models\Service;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Mackenzie Bonds: a deal is a bond application — loan amounts, the banks it went to, and the client's portal application. */
trait BondDeal
{
    /** The client's tracker follows the deal: a new stage (or closing/losing it) updates them. */
    public static function bootBondDeal(): void
    {
        static::updated(function ($deal) {
            if ($deal->wasChanged(['pipeline_stage_id', 'status'])) {
                rescue(fn () => app(\App\Services\Bonds\Applications::class)->stageChanged($deal->fresh(['stage', 'application.service', 'bankSubmissions']), $deal->wasChanged('pipeline_stage_id')));
            }
        });
    }

    public function initializeBondDeal(): void
    {
        $this->mergeCasts(['loan_amount' => 'decimal:2', 'purchase_price' => 'decimal:2', 'deposit_amount' => 'decimal:2', 'approved_amount' => 'decimal:2']);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function clientUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_user_id');
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referrer_user_id');
    }

    public function acceptedBank(): BelongsTo
    {
        return $this->belongsTo(Bank::class, 'accepted_bank_id');
    }

    public function bankSubmissions(): HasMany
    {
        return $this->hasMany(BankSubmission::class)->orderBy('id');
    }

    public function application(): HasOne
    {
        return $this->hasOne(Application::class);
    }
}
