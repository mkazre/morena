<?php

namespace App\Models;

use App\Casts\DateOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One commission payment to one agent (advance, balance or full), with the tax deducted. */
class CommissionPayslip extends Model
{
    use \App\Models\Concerns\Audited;

    protected $guarded = ['id'];

    public const ROLES = ['agent' => 'Selling / listing agent', 'co_agent' => 'Co-listing agent', 'referral' => 'Referral fee'];

    public const KINDS = ['advance' => 'Commission advance (bridging)', 'balance' => 'Balance on registration', 'full' => 'Commission on registration'];

    protected static function booted(): void
    {
        static::created(fn (self $p) => $p->number ?? $p->updateQuietly(['number' => 'CP-'.str_pad((string) $p->id, 5, '0', STR_PAD_LEFT)]));
    }

    protected function casts(): array
    {
        return [
            'paid_on' => DateOnly::class, 'gross' => 'float', 'tax' => 'float', 'tax_percent' => 'float',
            'other_deductions' => 'float', 'net' => 'float', 'workings' => 'array',
        ];
    }

    public function commission(): BelongsTo
    {
        return $this->belongsTo(Commission::class);
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function auditLabel(): string
    {
        return 'Commission payslip '.($this->number ?? '#'.$this->id);
    }
}
