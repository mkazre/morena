<?php

namespace App\Models\Insights;

/** A farming area an agent watches. */
class Watch extends InsightModel
{
    protected $table = 'ins_watches';

    protected function casts(): array
    {
        return ['suburbs' => 'array', 'email_weekly' => 'boolean', 'last_sent_at' => 'datetime'];
    }
}
