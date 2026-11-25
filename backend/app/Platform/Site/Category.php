<?php

namespace App\Platform\Site;

use Illuminate\Database\Eloquent\Model;

/** A blog category or a help centre topic. */
class Category extends Model
{
    protected $connection = 'central';

    protected $table = 'site_categories';

    protected $guarded = ['id'];

    public function articles()
    {
        return $this->hasMany(Article::class);
    }
}
