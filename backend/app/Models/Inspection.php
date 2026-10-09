<?php

namespace App\Models;

use App\Casts\DateOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A property condition report (incoming or outgoing). Rooms/items live in the `rooms` JSON column. */
class Inspection extends Model
{
    use Concerns\Audited;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'rooms' => 'array', 'meters' => 'array', 'signatures' => 'array',
            'inspection_date' => DateOnly::class, 'lease_start' => DateOnly::class, 'lease_end' => DateOnly::class,
            'ack_house_rules' => 'boolean', 'ack_pet_vaccinations' => 'boolean', 'has_pets' => 'boolean',
            'completed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::created(function (Inspection $i) {
            $i->updateQuietly(['reference' => 'INS-'.str_pad((string) $i->id, 5, '0', STR_PAD_LEFT)]);
        });
    }

    public function auditLabel(): string
    {
        return 'Inspection '.$this->reference.' — '.($this->property_address ?: 'no address');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'agent_id');
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }

    public function incoming(): BelongsTo
    {
        return $this->belongsTo(self::class, 'incoming_id');
    }

    public function media(): HasMany
    {
        return $this->hasMany(InspectionMedia::class);
    }

    public function isLocked(): bool
    {
        return $this->status === 'completed';
    }

    /** Items with a condition (or a 1–5 rating) out of all items. */
    public function progress(): array
    {
        $done = 0;
        $total = 0;
        foreach ($this->rooms ?? [] as $room) {
            foreach ($room['items'] as $item) {
                $total++;
                if (! empty($item['condition']) || ! empty($item['rating'])) {
                    $done++;
                }
            }
        }

        return ['done' => $done, 'total' => $total, 'percent' => $total ? (int) round($done / $total * 100) : 0];
    }
}
