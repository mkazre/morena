<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One uploaded file for an application document. */
class ApplicationFile extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public $timestamps = false;

    public function document(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(ApplicationDocument::class, 'application_document_id');
    }
}
