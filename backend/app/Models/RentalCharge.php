<?php

namespace App\Models;

use App\Models\Accounting\Invoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A trust-account amount for a rental: rent for a month, the deposit, a fee taken, a payout or a refund. */
class RentalCharge extends Model
{
    protected $guarded = ['id'];

    public const KINDS = ['rent' => 'Rent', 'deposit' => 'Deposit', 'management_fee' => 'Management fee', 'letting_fee' => 'Letting fee',
        'landlord_payout' => 'Paid to landlord', 'deposit_refund' => 'Deposit refund', 'deposit_interest' => 'Deposit interest'];

    protected function casts(): array
    {
        return ['amount' => 'float', 'fee_taken' => 'boolean'];
    }

    public function rental(): BelongsTo
    {
        return $this->belongsTo(Rental::class);
    }

    /** The trust invoice (rent / deposit) — read across books on purpose: it always lives in the trust account. */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class)->withoutGlobalScope('book');
    }
}
