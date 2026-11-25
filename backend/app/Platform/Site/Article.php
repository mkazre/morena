<?php

namespace App\Platform\Site;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** A blog post (area "blog") or a help centre article (area "help"). */
class Article extends Model
{
    protected $connection = 'central';

    protected $table = 'site_articles';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['published_at' => 'datetime', 'featured' => 'boolean', 'old_slugs' => 'array'];
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function cover()
    {
        return $this->belongsTo(Media::class, 'cover_id');
    }

    /** What visitors see. */
    public function scopeLive(Builder $q): Builder
    {
        return $q->where('status', 'published')->where('published_at', '<=', now());
    }

    public function state(): string
    {
        return $this->status !== 'published' ? 'draft' : ($this->published_at?->isFuture() ? 'scheduled' : 'published');
    }

    public function minutes(): int
    {
        return max(1, (int) ceil(str_word_count(Html::text($this->body)) / 200));
    }

    public function path(): string
    {
        return ($this->area === 'blog' ? '/blog/' : '/help-centre/').$this->slug;
    }

    public function description(): string
    {
        return $this->seo_description ?: ($this->excerpt ?: Html::text($this->body, 160));
    }
}
