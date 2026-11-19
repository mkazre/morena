<?php

namespace App\Models\Insights;

use Illuminate\Database\Eloquent\Model;

/** Property Insights data lives on its own connection (shared between agencies in the SaaS). */
abstract class InsightModel extends Model
{
    protected $guarded = ['id'];

    public function getConnectionName()
    {
        return config('insights.connection') ?: parent::getConnectionName();
    }
}
