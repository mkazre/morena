<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Daily count of one kind of visit / tap on a business card. */
class AgentCardStat extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];
}
