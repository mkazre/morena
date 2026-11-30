<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A message between the client and their consultant about one application. */
class ApplicationMessage extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['from_client' => 'boolean', 'read_at' => 'datetime', 'created_at' => 'datetime'];
    }

    public $timestamps = false;

    public function application(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
