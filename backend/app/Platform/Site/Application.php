<?php

namespace App\Platform\Site;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/** Someone who applied for a vacancy. Personal information: deleted with its CV after KEEP_MONTHS (see site:tidy). */
class Application extends Model
{
    protected $connection = 'central';

    protected $table = 'site_applications';

    protected $guarded = ['id'];

    public const STAGES = ['new' => 'New', 'shortlist' => 'Shortlisted', 'interview' => 'Interview', 'offer' => 'Offer', 'hired' => 'Hired', 'declined' => 'Declined'];

    public const KEEP_MONTHS = 12;

    public function job()
    {
        return $this->belongsTo(Job::class);
    }

    protected static function booted(): void
    {
        static::deleted(function (self $a) {
            if ($a->cv_path) {
                rescue(fn () => Storage::delete($a->cv_path));
            }
        });
    }
}
