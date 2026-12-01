<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A personal link a consultant sends a client: it opens one service, and the application comes back to that consultant. */
class ApplicationInvite extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['emailed_at' => 'datetime', 'used_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function url(): string
    {
        return url('/client/#/apply/'.$this->service->slug.'?invite='.$this->token);
    }

    public function usable(): bool
    {
        return ! $this->expires_at || $this->expires_at->isFuture();
    }
}
