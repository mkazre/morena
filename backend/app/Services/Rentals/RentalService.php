<?php

namespace App\Services\Rentals;

use App\Models\Rental;
use App\Models\RentalStage;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The rentals pipeline: create, move through the stages (with dates), notes, lose / reopen. */
class RentalService
{
    public function create(array $data, ?User $by): Rental
    {
        return DB::transaction(function () use ($data, $by) {
            $stage = isset($data['rental_stage_id']) ? RentalStage::findOrFail($data['rental_stage_id']) : RentalStage::ordered()->firstOrFail();
            $rental = Rental::create([...$data, 'rental_stage_id' => $stage->id, 'status' => $this->statusFor($stage, 'open'),
                'stage_entered_at' => now(), 'created_by' => $by?->id]);
            $rental->stageHistory()->create(['rental_stage_id' => $stage->id, 'entered_at' => now()]);
            $this->log($rental, $by, 'Rental created at '.$stage->name);

            return $rental;
        });
    }

    public function moveTo(Rental $rental, RentalStage $stage, ?User $by, ?string $on = null): Rental
    {
        if ($rental->rental_stage_id === $stage->id) {
            return $rental;
        }
        $at = $on ? Carbon::parse($on)->setTime(9, 0) : now();

        return DB::transaction(function () use ($rental, $stage, $by, $at) {
            $rental->stageHistory()->whereNull('exited_at')->update(['exited_at' => $at]);
            $rental->stageHistory()->create(['rental_stage_id' => $stage->id, 'entered_at' => $at]);
            $from = $rental->stage?->name;
            $rental->update(['rental_stage_id' => $stage->id, 'stage_entered_at' => $at,
                'status' => $rental->status === 'lost' ? 'lost' : $this->statusFor($stage, $rental->status)]);
            $this->log($rental, $by, 'Moved from '.$from.' to '.$stage->name);

            return $rental->fresh();
        });
    }

    /** Historical / corrected dates: when the rental started and the date each stage was reached (as for sales deals). */
    public function setTimeline(Rental $rental, ?string $startedOn, array $dates, ?User $by): Rental
    {
        $stages = RentalStage::ordered()->get()->keyBy('id');
        $dated = collect($dates)->filter()->map(fn ($d) => Carbon::parse($d)->setTime(9, 0))
            ->filter(fn ($d, $id) => $stages->has($id))->sortBy(fn ($d, $id) => [$d->timestamp, $stages[$id]->position]);
        if ($dated->isEmpty()) {
            throw ValidationException::withMessages(['stages' => 'Give at least the date the rental entered its first stage.']);
        }
        $started = $startedOn ? Carbon::parse($startedOn)->setTime(9, 0) : $dated->first();
        if ($started->gt($dated->first())) {
            throw ValidationException::withMessages(['started_on' => 'The start date can’t be after the first stage date.']);
        }
        if ($dated->last()->isFuture()) {
            throw ValidationException::withMessages(['stages' => 'Stage dates can’t be in the future.']);
        }

        return DB::transaction(function () use ($rental, $stages, $dated, $started, $by) {
            $rental->stageHistory()->delete();
            $ids = $dated->keys()->values();
            foreach ($ids as $i => $stageId) {
                $next = $ids[$i + 1] ?? null;
                $rental->stageHistory()->create(['rental_stage_id' => $stageId, 'entered_at' => $dated[$stageId], 'exited_at' => $next ? $dated[$next] : null]);
            }
            $current = $stages[$ids->last()];
            $status = $rental->status === 'lost' ? 'lost' : $this->statusFor($current, 'open');
            $rental->forceFill(['rental_stage_id' => $current->id, 'created_at' => $started, 'stage_entered_at' => $dated[$current->id], 'status' => $status])->save();
            $this->log($rental, $by, 'Pipeline dates set: started '.$started->format('j M Y').', now at '.$current->name.' since '.$dated[$current->id]->format('j M Y'));

            return $rental->fresh();
        });
    }

    public function lose(Rental $rental, string $reason, ?User $by): Rental
    {
        $rental->update(['status' => 'lost', 'lost_reason' => $reason]);
        $this->log($rental, $by, 'Marked as lost: '.(Rental::LOST_REASONS[$reason] ?? $reason));

        return $rental;
    }

    public function reopen(Rental $rental, ?User $by): Rental
    {
        $rental->update(['status' => $this->statusFor($rental->stage, 'open'), 'lost_reason' => null]);
        $this->log($rental, $by, 'Reopened');

        return $rental;
    }

    /** Reaching an "active" stage starts the lease (rent billing); an "ended" stage closes it; later stages keep it active. */
    private function statusFor(RentalStage $stage, string $current): string
    {
        if ($stage->effect === 'active') {
            return 'active';
        }
        if ($stage->effect === 'ended') {
            return 'ended';
        }
        $active = RentalStage::where('effect', 'active')->orderBy('position')->first();

        return $active && $stage->position > $active->position ? 'active' : 'open';
    }

    public function log(Rental $rental, ?User $by, string $text, string $type = 'system'): void
    {
        $rental->activity()->create(['user_id' => $by?->id, 'type' => $type, 'body' => $text, 'created_at' => now()]);
    }
}
