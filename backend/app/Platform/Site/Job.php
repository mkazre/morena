<?php

namespace App\Platform\Site;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** A vacancy on the careers page. */
class Job extends Model
{
    protected $connection = 'central';

    protected $table = 'site_jobs';

    protected $guarded = ['id'];

    public const TYPES = ['Full-time', 'Part-time', 'Contract', 'Internship'];

    protected function casts(): array
    {
        return ['closes_on' => 'date'];
    }

    public function applications()
    {
        return $this->hasMany(Application::class);
    }

    /** Open, and its closing date (if any) has not passed. */
    public function scopeLive(Builder $q): Builder
    {
        return $q->where('status', 'open')->where(fn ($w) => $w->whereNull('closes_on')->orWhereDate('closes_on', '>=', now()->toDateString()));
    }

    public function state(): string
    {
        return $this->status === 'open' && $this->closes_on && $this->closes_on->lt(now()->startOfDay()) ? 'closed' : $this->status;
    }
}
