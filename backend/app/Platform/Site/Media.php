<?php

namespace App\Platform\Site;

use Illuminate\Database\Eloquent\Model;

/** A picture used on the website (kept with the other uploaded files, shown publicly at /site-media/{id}/{name}). */
class Media extends Model
{
    protected $connection = 'central';

    protected $table = 'site_media';

    protected $guarded = ['id'];

    public function url(): string
    {
        return '/site-media/'.$this->id.'/'.rawurlencode($this->name);
    }

    public function out(): array
    {
        return $this->only(['id', 'name', 'alt', 'size', 'width', 'height']) + ['url' => $this->url(), 'at' => $this->created_at?->toIso8601String()];
    }

    /** Titles of the articles and jobs it is used in. */
    public function usedIn(): array
    {
        $in = '%/site-media/'.$this->id.'/%';

        return Article::where('cover_id', $this->id)->orWhere('body', 'like', $in)->pluck('title')->concat(Job::where('body', 'like', $in)->pluck('title'))->unique()->values()->all();
    }
}
