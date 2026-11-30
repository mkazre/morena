<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A document an application needs (from the service, or asked for later by the consultant) and its files. */
class ApplicationDocument extends Model
{
    protected $guarded = ['id'];

    public const STATUSES = ['outstanding' => 'Needed', 'uploaded' => 'Uploaded — being checked', 'accepted' => 'Accepted', 'rejected' => 'Please upload again', 'waived' => 'Not needed'];

    protected function casts(): array
    {
        return ['required' => 'boolean', 'reviewed_at' => 'datetime', 'due_on' => 'date'];
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    public function serviceDocument(): BelongsTo
    {
        return $this->belongsTo(ServiceDocument::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(ApplicationFile::class)->orderBy('id');
    }

    /** Still waiting on the client? */
    public function open(): bool
    {
        return in_array($this->status, ['outstanding', 'rejected'], true);
    }
}
