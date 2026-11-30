<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A document a service asks for (possibly only for some answers or kinds of client). */
class ServiceDocument extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['required' => 'boolean', 'multiple' => 'boolean', 'show_if' => 'array', 'client_types' => 'array'];
    }

    public function service(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Service::class);
    }
}
