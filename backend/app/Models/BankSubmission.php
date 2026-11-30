<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One application sent to one bank, and the bank's answer. */
class BankSubmission extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount_requested' => 'decimal:2', 'approved_amount' => 'decimal:2', 'interest_rate' => 'decimal:3', 'prime_offset' => 'decimal:3', 'monthly_instalment' => 'decimal:2', 'client_visible' => 'boolean', 'submitted_at' => 'datetime', 'decided_at' => 'datetime', 'accepted_at' => 'datetime'];
    }

    public const STATUSES = ['submitted' => 'Submitted', 'more_info' => 'Bank needs more information', 'approved' => 'Approved', 'declined' => 'Declined', 'accepted' => 'Offer accepted', 'withdrawn' => 'Withdrawn'];

    public function deal(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    public function bank(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Bank::class);
    }
}
