<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;

/** A photo or video attached to an inspection, a room, or a single checklist item. */
class InspectionMedia extends Model
{
    protected $table = 'inspection_media';

    protected $guarded = ['id'];

    public function inspection(): BelongsTo
    {
        return $this->belongsTo(Inspection::class);
    }

    /** Time-limited link that works in <img>/<video> tags, the mobile app and PDF export without a session. */
    public function url(): string
    {
        return URL::temporarySignedRoute('inspection.media', now()->addHours(12), ['media' => $this->id]);
    }

    public function present(): array
    {
        return [
            'id' => $this->id, 'room_key' => $this->room_key, 'item_key' => $this->item_key, 'kind' => $this->kind,
            'mime_type' => $this->mime_type, 'size_bytes' => $this->size_bytes, 'caption' => $this->caption,
            'url' => $this->url(), 'at' => $this->created_at?->toIso8601String(),
        ];
    }
}
