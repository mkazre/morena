<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RentalStageHistory extends Model
{
    protected $table = 'rental_stage_history';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['entered_at' => 'datetime', 'exited_at' => 'datetime'];
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(RentalStage::class, 'rental_stage_id');
    }
}
