<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Kinds of client who register on the portal (individual, estate agent, company, trust, …). */
class ClientType extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_business' => 'boolean', 'is_partner' => 'boolean', 'active' => 'boolean'];
    }

    public static function ordered()
    {
        return static::query()->orderBy('position')->orderBy('id');
    }
}
