<?php

namespace App\Models;

use App\Services\Intake;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A client's application for a service, made in the portal. It starts as a draft (in the browser, before the client
 * has an account), becomes a deal on the pipeline when it is submitted, and the client follows that deal's stages.
 */
class Application extends Model
{
    protected $guarded = ['id'];

    public const STATUSES = ['draft' => 'Not sent yet', 'submitted' => 'Received', 'in_progress' => 'In progress', 'approved' => 'Approved',
        'declined' => 'Declined', 'registered' => 'Registered', 'withdrawn' => 'Withdrawn', 'completed' => 'Completed'];

    protected function casts(): array
    {
        return ['answers' => 'array', 'consents' => 'array', 'submitted_at' => 'datetime'];
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function consultant(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'consultant_id');
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(ApplicationDocument::class)->orderBy('position')->orderBy('id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(ApplicationMessage::class)->orderBy('id');
    }

    /** MB-2026-00042 */
    public function assignReference(): void
    {
        if (! $this->reference) {
            $this->forceFill(['reference' => 'MB-'.now()->format('Y').'-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT)])->save();
        }
    }

    /**
     * Brings the list of documents in line with the answers: adds what now applies, drops what no longer applies
     * (unless something was uploaded or the consultant asked for it).
     */
    public function syncDocuments(): void
    {
        $this->loadMissing('service.documents');
        $want = collect(Intake::documents($this->service, $this->answers ?? [], $this->client_type))->keyBy('id');
        $have = $this->documents()->withCount('files')->get();
        foreach ($have as $d) {
            if ($d->service_document_id && ! $want->has($d->service_document_id) && ! $d->files_count && ! $d->requested_by) {
                $d->delete();
            }
        }
        $haveIds = $have->pluck('service_document_id')->filter()->all();
        foreach ($want as $id => $sd) {
            if (! in_array($id, $haveIds, true)) {
                $this->documents()->create(['service_document_id' => $id, 'name' => $sd['name'], 'description' => $sd['description'],
                    'required' => $sd['required'], 'position' => $sd['position']]);
            }
        }
    }

    /** Where the application stands, from its deal. */
    public function currentStatus(): string
    {
        if (! $this->submitted_at) {
            return 'draft';
        }
        $deal = $this->deal;
        if (! $deal) {
            return $this->status === 'draft' ? 'submitted' : $this->status;
        }
        if ($deal->status === 'lost') {
            return $deal->lost_reason === 'bond_declined' ? 'declined' : 'withdrawn';
        }
        if ($deal->status === 'closed') {
            return $this->service && ! $this->service->goes_to_banks ? 'completed' : 'registered';
        }
        if ($deal->approved_amount || $deal->bankSubmissions->whereIn('status', ['approved', 'accepted'])->isNotEmpty()) {
            return 'approved';
        }

        return $deal->stage && $deal->stage->position > 0 ? 'in_progress' : 'submitted';
    }

    public function refreshStatus(): void
    {
        $s = $this->currentStatus();
        if ($s !== $this->status) {
            $this->forceFill(['status' => $s])->save();
        }
    }

    /** Applicant's name: their answer, else the account's name. */
    public function applicantLabel(): string
    {
        $a = $this->answers ?? [];

        return trim((string) ($a['client_name'] ?? $a['full_name'] ?? $a['entity_name'] ?? $this->applicant_name ?? $this->user?->name ?? 'Applicant'));
    }
}
