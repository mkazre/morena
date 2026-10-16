<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ArchiveItem extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['data' => 'array'];
    }
}
