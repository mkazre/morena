<?php

namespace App\Platform\Models;

use Illuminate\Database\Eloquent\Model;

/** Timeline of an agency: provisioned, migrated, status changes, payments (phase 6) … */
class TenantEvent extends Model
{
    protected $connection = 'central';

    protected $guarded = ['id'];

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['data' => 'array'];
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }
}
