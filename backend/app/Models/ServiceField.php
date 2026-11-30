<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One question on a service's intake form. */
class ServiceField extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['options' => 'array', 'required' => 'boolean', 'show_if' => 'array', 'client_types' => 'array'];
    }

    public function service(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Service::class);
    }
}
