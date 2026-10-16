<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Custom commission for one deal, applying from a pipeline stage onwards. */
class DealCommissionRule extends Model
{
    use \App\Models\Concerns\Audited;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['value' => 'float', 'agent_split_percent' => 'float'];
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(PipelineStage::class, 'pipeline_stage_id');
    }

    public function commissionFor(float $sale): float
    {
        return round($this->type === 'amount' ? $this->value : $sale * $this->value / 100, 2);
    }

    public function label(): string
    {
        return ($this->type === 'amount' ? 'R '.number_format($this->value, 2) : rtrim(rtrim(number_format($this->value, 2), '0'), '.').'% of price')
            .($this->agent_split_percent !== null ? ', agent split '.rtrim(rtrim(number_format($this->agent_split_percent, 2), '0'), '.').'%' : '');
    }

    public function auditLabel(): string
    {
        return 'Custom commission on deal #'.$this->deal_id;
    }
}
