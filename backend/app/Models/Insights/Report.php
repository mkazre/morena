<?php

namespace App\Models\Insights;

/** A generated, shareable insights report. */
class Report extends InsightModel
{
    protected $table = 'ins_reports';

    protected function casts(): array
    {
        return ['params' => 'array', 'snapshot' => 'array', 'last_viewed_at' => 'datetime'];
    }

    public const TYPES = ['property' => 'Property report', 'area' => 'Area & street report', 'scheme' => 'Estate & sectional scheme report',
        'market' => 'Market insights', 'valuation' => 'Valuation report'];

    public function url(): string
    {
        return url('/insights/r/'.$this->token);
    }
}
