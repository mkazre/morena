<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One delete (a record and its dependents, a clean-up or a finance reset), restorable. */
class ArchiveBatch extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['summary' => 'array', 'deleted_at' => 'datetime', 'restored_at' => 'datetime'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(ArchiveItem::class);
    }
}
