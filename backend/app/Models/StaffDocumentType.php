<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/** A document HR requires on every staff member's file (ID, CV, FFC certificate, signed contract …). */
class StaffDocumentType extends Model
{
    public const APPLIES_TO = ['everyone' => 'Everyone', 'agents' => 'Agents only', 'office' => 'Office staff only'];

    public const STAGES = ['joining' => 'When they join', 'leaving' => 'When they leave'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['required' => 'boolean', 'has_expiry' => 'boolean', 'staff_can_upload' => 'boolean'];
    }

    public function scopeOrdered(Builder $q): Builder
    {
        return $q->orderBy('position')->orderBy('id');
    }

    /** Does this requirement apply to this person (agents vs office staff, and "on leaving" docs only once they've left)? */
    public function appliesTo(Staff $staff): bool
    {
        if ($this->applies_to === 'agents' && ! $staff->isAgent()) {
            return false;
        }
        if ($this->applies_to === 'office' && $staff->isAgent()) {
            return false;
        }

        return $this->stage !== 'leaving' || $staff->status === 'terminated' || $staff->end_date !== null;
    }

    /**
     * One person's checklist: every requirement with its status (ok / expiring / expired / missing / optional / na) and
     * the latest document filed against it.
     *
     * @param  Collection<int, StaffDocumentType>  $types
     * @param  Collection<int, Document>  $docs  the person's documents tagged with a requirement
     */
    public static function checklist(Staff $staff, Collection $types, Collection $docs): array
    {
        $byType = $docs->sortByDesc('id')->groupBy('staff_document_type_id');
        $items = $types->map(function (StaffDocumentType $t) use ($staff, $byType) {
            /** @var Document|null $d */
            $d = $byType->get($t->id)?->first();
            $applies = $t->appliesTo($staff);
            $days = $d?->expires_on ? (int) now()->startOfDay()->diffInDays($d->expires_on, false) : null;
            $status = match (true) {
                ! $applies && ! $d => 'na',
                ! $d => $t->required ? 'missing' : 'optional',
                $days !== null && $days < 0 => 'expired',
                $days !== null && $days <= 30 => 'expiring',
                default => 'ok',
            };

            return [
                'type_id' => $t->id, 'name' => $t->name, 'description' => $t->description, 'required' => $t->required && $applies,
                'has_expiry' => $t->has_expiry, 'staff_can_upload' => $t->staff_can_upload, 'status' => $status,
                'document' => $d ? [
                    'id' => $d->id, 'name' => $d->name, 'version' => $d->version, 'expires_on' => $d->expires_on?->toDateString(), 'days_left' => $days,
                    'uploaded_at' => $d->updated_at?->toIso8601String(), 'size_bytes' => $d->size_bytes,
                    'view_url' => '/api/v1/documents/'.$d->id.'/download?inline=1', 'download_url' => '/api/v1/documents/'.$d->id.'/download',
                ] : null,
            ];
        })->values();

        $needed = $items->where('required', true);
        $done = $needed->whereIn('status', ['ok', 'expiring'])->count();

        return [
            'items' => $items->all(),
            'needed' => $needed->count(),
            'done' => $done,
            'missing' => $needed->where('status', 'missing')->count(),
            'expired' => $items->where('status', 'expired')->count(),
            'expiring' => $items->where('status', 'expiring')->count(),
            'percent' => $needed->count() ? (int) round($done / $needed->count() * 100) : 100,
        ];
    }

    public function present(): array
    {
        return [
            'id' => $this->id, 'name' => $this->name, 'description' => $this->description, 'applies_to' => $this->applies_to,
            'applies_label' => self::APPLIES_TO[$this->applies_to] ?? $this->applies_to, 'stage' => $this->stage, 'stage_label' => self::STAGES[$this->stage] ?? $this->stage,
            'required' => $this->required, 'has_expiry' => $this->has_expiry, 'staff_can_upload' => $this->staff_can_upload, 'position' => $this->position,
        ];
    }
}
