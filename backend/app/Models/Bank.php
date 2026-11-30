<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Lenders Mackenzie submits applications to. */
class Bank extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public static function ordered()
    {
        return static::query()->orderBy('position')->orderBy('id');
    }
}
