<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Rental;
use App\Models\RentalCharge;
use App\Models\RentalStage;
use App\Services\Archiver;
use App\Services\Rentals\RentalService;
use App\Services\Rentals\TrustService;
use App\Support\Csv;
use App\Support\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** The rentals pipeline (separate from sales deals) and each rental's trust-account money. */
class RentalController extends Controller
{
    public function __construct(private RentalService $rentals, private TrustService $trust) {}

    private function scoped(Request $request): Builder
    {
        $u = $request->user();
        if ($u->hasRole('finance')) {
            return Rental::query(); // finance runs the trust account for every rental
        }
        $q = Scope::apply(Rental::query(), $u, fn ($q, $id) => $q->where('agent_id', $id));

        return Scope::filters($q, $request, $u, fn ($q, $id) => $q->where('agent_id', $id));
    }

    private function find(Request $request, int $id): Rental
    {
        return $this->scoped($request)->findOrFail($id);
    }

    public function index(Request $request)
    {
        $q = $this->scoped($request)->with(['stage', 'agent.user'])
            ->when($request->filled('status'), fn ($q) => $q->whereIn('status', explode(',', (string) $request->string('status'))))
            ->when($request->filled('stage_id'), fn ($q) => $q->where('rental_stage_id', $request->integer('stage_id')))
            ->when($request->filled('search'), fn ($q) => $q->search(trim((string) $request->string('search'))))
            ->latest('updated_at');

        return ['data' => $q->limit(min($request->integer('per_page', 300), 1000))->get()->map(fn ($r) => $this->row($r)),
            'stages' => RentalStage::ordered()->get(['id', 'name', 'color_hex', 'effect', 'position'])];
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $data['agent_id'] ??= $request->user()->hasRole('agent') ? Scope::staffId($request->user()) : null;
        $data['branch_id'] ??= $request->user()->branch_id;
        $rental = $this->rentals->create($data, $request->user());

        return $this->show($request, $rental->id);
    }

    public function update(Request $request, int $id)
    {
        $rental = $this->find($request, $id);
        $rental->update($this->validated($request, true));
        if ($rental->tenant_contact_id || $rental->landlord_contact_id || $rental->agency_contact_id) {
            $this->trust->ensureParties($rental); // keep names / contact details in the books in step
        }
        $this->rentals->log($rental, $request->user(), 'Details updated');

        return $this->show($request, $rental->id);
    }

    public function destroy(Request $request, int $id)
    {
        $rental = $this->find($request, $id);
        abort_if($rental->charges()->exists(), 422, 'This rental has trust-account transactions. Void them in the Trust Account books first (or use Finance reset for test data), then delete the rental.');
        Archiver::deleteOne($request, 'rental', 'rentals', $rental->id, $rental->reference.' '.$rental->title());

        return response()->noContent();
    }

    public function show(Request $request, int $id)
    {
        $rental = $this->find($request, $id)->load(['stage', 'agent.user', 'listing', 'stageHistory', 'activity.user', 'documents.category', 'charges.invoice']);
        $stages = RentalStage::ordered()->with('documentTemplates')->get();
        $idx = $stages->search(fn ($s) => $s->id === $rental->rental_stage_id);
        $required = $stages->take($idx + 1)->flatMap->documentTemplates->unique('id')->values()->map(function ($t) use ($rental) {
            $doc = $rental->documents->sortByDesc('id')->first(fn ($d) => str_contains(mb_strtolower($d->name), mb_strtolower($t->name)));

            return ['name' => $t->name, 'received' => (bool) $doc, 'document_id' => $doc?->id,
                'download_url' => $doc ? '/api/v1/documents/'.$doc->id.'/download' : null,
                'template_url' => $t->current_version_id ? '/api/v1/document-templates/'.$t->id.'/download' : null];
        });
        $entered = $rental->stageHistory->groupBy('rental_stage_id')->map(fn ($h) => $h->sortBy('entered_at')->first()->entered_at?->toDateString());
        $u = $request->user();
        $money = $u->hasAnyRole(['admin', 'finance']);

        return $this->row($rental) + [
            'detail' => collect($rental->getAttributes())->except(['created_by'])->merge([
                'lease_start' => $rental->lease_start?->toDateString(), 'lease_end' => $rental->lease_end?->toDateString()]),
            'stages' => $stages->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'color_hex' => $s->color_hex, 'effect' => $s->effect,
                'reached_on' => $entered[$s->id] ?? null]),
            'started_on' => $rental->created_at?->toDateString(),
            'required_documents' => $required,
            'documents' => $rental->documents->sortByDesc('id')->values()->map(fn ($d) => ['id' => $d->id, 'name' => $d->name, 'category' => $d->category?->name,
                'uploaded' => $d->created_at?->toDateString(), 'download_url' => '/api/v1/documents/'.$d->id.'/download']),
            'activity' => $rental->activity->take(60)->map(fn ($a) => ['id' => $a->id, 'type' => $a->type, 'body' => $a->body, 'by' => $a->user?->name, 'at' => $a->created_at?->toIso8601String()]),
            'letting_fee' => $rental->lettingFee(),
            'trust' => $money ? $this->trust->summary($rental) : null,
            'charges' => $money ? $rental->charges->sortByDesc('id')->values()->map(fn ($c) => ['id' => $c->id, 'kind' => $c->kind, 'label' => RentalCharge::KINDS[$c->kind],
                'period' => $c->period, 'amount' => $c->amount, 'date' => $c->created_at?->toDateString(), 'invoice_id' => $c->invoice_id,
                'invoice' => $c->invoice?->number, 'invoice_status' => $c->invoice?->status, 'balance_due' => $c->invoice ? round($c->invoice->balanceDue(), 2) : null]) : [],
            'can' => ['edit' => true, 'money' => $money, 'delete' => $u->hasRole('admin'), 'edit_dates' => $u->hasAnyRole(['admin', 'branch_manager'])],
            'lost_reasons' => Rental::LOST_REASONS,
        ];
    }

    public function move(Request $request, int $id)
    {
        $rental = $this->find($request, $id);
        $d = $request->validate(['rental_stage_id' => ['required', 'exists:rental_stages,id'], 'date' => ['nullable', 'date', 'before_or_equal:today']]);
        $this->rentals->moveTo($rental, RentalStage::findOrFail($d['rental_stage_id']), $request->user(), $d['date'] ?? null);

        return $this->show($request, $id);
    }

    public function timeline(Request $request, int $id)
    {
        abort_unless($request->user()->hasAnyRole(['admin', 'branch_manager']), 403);
        $d = $request->validate(['started_on' => ['nullable', 'date'], 'stages' => ['required', 'array'], 'stages.*' => ['nullable', 'date']]);
        $this->rentals->setTimeline($this->find($request, $id), $d['started_on'] ?? null, $d['stages'], $request->user());

        return $this->show($request, $id);
    }

    public function note(Request $request, int $id)
    {
        $rental = $this->find($request, $id);
        $this->rentals->log($rental, $request->user(), $request->validate(['body' => ['required', 'string', 'max:5000']])['body'], 'note');

        return $this->show($request, $id);
    }

    public function lose(Request $request, int $id)
    {
        $d = $request->validate(['reason' => ['required', Rule::in(array_keys(Rental::LOST_REASONS))]]);
        $this->rentals->lose($this->find($request, $id), $d['reason'], $request->user());

        return $this->show($request, $id);
    }

    public function reopen(Request $request, int $id)
    {
        $this->rentals->reopen($this->find($request, $id), $request->user());

        return $this->show($request, $id);
    }

    // ---- Trust money (admin / finance) ---------------------------------------------------------

    public function billRent(Request $request, int $id)
    {
        $d = $request->validate(['period' => ['required', 'date_format:Y-m']]);
        $c = $this->trust->billRent($this->find($request, $id), $d['period'], $request->user());
        abort_if(! $c, 422, 'Rent for '.$d['period'].' is already invoiced.');

        return $this->show($request, $id);
    }

    public function billDeposit(Request $request, int $id)
    {
        $d = $request->validate(['amount' => ['nullable', 'numeric', 'min:0.01'], 'date' => ['nullable', 'date']]);
        $this->trust->billDeposit($this->find($request, $id), $d['amount'] ?? null, $d['date'] ?? null, $request->user());

        return $this->show($request, $id);
    }

    public function payLandlord(Request $request, int $id)
    {
        $d = $request->validate(['date' => ['required', 'date'], 'amount' => ['nullable', 'numeric', 'min:0'], 'reference' => ['nullable', 'string', 'max:100']]);
        $out = $this->trust->payLandlord($this->find($request, $id), $d['date'], isset($d['amount']) ? (float) $d['amount'] : null, $request->user(), $d['reference'] ?? null);

        return $this->show($request, $id) + ['result' => $out];
    }

    public function refundDeposit(Request $request, int $id)
    {
        $d = $request->validate(['date' => ['required', 'date'], 'deductions' => ['nullable', 'numeric', 'min:0'], 'note' => ['nullable', 'string', 'max:255']]);
        $out = $this->trust->refundDeposit($this->find($request, $id), $d['date'], (float) ($d['deductions'] ?? 0), $d['note'] ?? null, $request->user());

        return $this->show($request, $id) + ['result' => $out];
    }

    // ---- Import past rentals (CSV with stage dates) ----------------------------------------------

    public function importTemplate()
    {
        $stages = RentalStage::ordered()->pluck('name');
        $head = ['property_address', 'unit', 'landlord_name', 'landlord_phone', 'landlord_email', 'tenant_name', 'tenant_phone', 'tenant_email',
            'monthly_rent', 'deposit', 'lease_start', 'lease_end', 'mandate_type', 'management_fee_percent', 'letting_fee_percent', 'started_on', ...$stages->all()];
        $sample = ['12 Jacaranda St, Akasia', 'Unit 4', 'J Mokoena', '0821234567', 'landlord@example.com', 'T Dlamini', '0837654321', '', '8500', '8500',
            '2025-03-01', '2026-02-28', 'managed', '8', '8', '2025-01-10', ...$stages->map(fn ($s, $i) => $i < 9 ? '2025-01-'.(10 + $i * 2) : '')->all()];
        $csv = implode(',', array_map(fn ($v) => '"'.str_replace('"', '""', $v).'"', $head))."\n".implode(',', array_map(fn ($v) => '"'.$v.'"', $sample))."\n";

        return response($csv, 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="rentals-import-template.csv"']);
    }

    public function import(Request $request)
    {
        abort_unless($request->user()->hasAnyRole(['admin', 'branch_manager']), 403);
        $request->validate(['file' => ['required', 'file', 'max:5120']]);
        $rows = Csv::rows($request->file('file')->getRealPath());
        $stages = RentalStage::ordered()->get();
        $byName = $stages->keyBy(fn ($s) => mb_strtolower(trim($s->name)));
        $made = 0;
        $errors = [];
        foreach ($rows as $i => $row) {
            $row = collect($row)->mapWithKeys(fn ($v, $k) => [mb_strtolower(trim((string) $k)) => is_string($v) ? trim($v) : $v]);
            if (! $row->get('property_address')) {
                $errors[] = 'Row '.($i + 2).': property_address is required.';

                continue;
            }
            try {
                DB::transaction(function () use ($row, $byName, $request, &$made) {
                    $num = fn ($k) => is_numeric(str_replace([' ', ','], ['', '.'], (string) $row->get($k))) ? (float) str_replace([' ', ','], ['', '.'], (string) $row->get($k)) : 0;
                    $date = fn ($k) => $row->get($k) ? \Carbon\Carbon::parse($row->get($k))->toDateString() : null;
                    $rental = $this->rentals->create([
                        'property_address' => $row->get('property_address'), 'unit' => $row->get('unit') ?: null,
                        'landlord_name' => $row->get('landlord_name') ?: null, 'landlord_phone' => $row->get('landlord_phone') ?: null, 'landlord_email' => $row->get('landlord_email') ?: null,
                        'tenant_name' => $row->get('tenant_name') ?: null, 'tenant_phone' => $row->get('tenant_phone') ?: null, 'tenant_email' => $row->get('tenant_email') ?: null,
                        'monthly_rent' => $num('monthly_rent'), 'deposit' => $num('deposit'), 'lease_start' => $date('lease_start'), 'lease_end' => $date('lease_end'),
                        'mandate_type' => $row->get('mandate_type') === 'letting_only' ? 'letting_only' : 'managed',
                        'management_fee_percent' => $num('management_fee_percent'), 'letting_fee_type' => 'percent', 'letting_fee_value' => $num('letting_fee_percent'),
                        'branch_id' => $request->user()->branch_id,
                    ], $request->user());
                    $dates = $byName->mapWithKeys(fn ($s, $name) => [$s->id => $date($name)])->filter()->all();
                    if ($dates) {
                        $this->rentals->setTimeline($rental, $date('started_on'), $dates, $request->user());
                    }
                    $made++;
                });
            } catch (\Throwable $e) {
                $errors[] = 'Row '.($i + 2).': '.($e instanceof \Illuminate\Validation\ValidationException ? collect($e->errors())->flatten()->first() : $e->getMessage());
            }
        }

        return ['created' => $made, 'errors' => array_slice($errors, 0, 50)];
    }

    // ---- helpers ---------------------------------------------------------------------------------

    private function validated(Request $request, bool $partial = false): array
    {
        $s = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'property_address' => [$s, 'string', 'max:255'], 'unit' => ['nullable', 'string', 'max:60'],
            'property_type' => ['sometimes', Rule::in(['residential', 'commercial'])],
            'listing_id' => ['nullable', 'exists:listings,id'], 'agent_id' => ['nullable', 'exists:staff,id'], 'branch_id' => ['nullable', 'exists:branches,id'],
            'rental_stage_id' => [$partial ? 'prohibited' : 'nullable', 'exists:rental_stages,id'],
            'landlord_name' => ['nullable', 'string', 'max:255'], 'landlord_phone' => ['nullable', 'string', 'max:40'], 'landlord_email' => ['nullable', 'email', 'max:255'],
            'landlord_id_number' => ['nullable', 'string', 'max:30'], 'landlord_bank_details' => ['nullable', 'string', 'max:255'],
            'tenant_name' => ['nullable', 'string', 'max:255'], 'tenant_phone' => ['nullable', 'string', 'max:40'], 'tenant_email' => ['nullable', 'email', 'max:255'],
            'tenant_id_number' => ['nullable', 'string', 'max:30'],
            'mandate_type' => ['sometimes', Rule::in(['managed', 'letting_only'])],
            'monthly_rent' => ['sometimes', 'numeric', 'min:0'], 'deposit' => ['sometimes', 'numeric', 'min:0'],
            'rent_due_day' => ['sometimes', 'integer', 'between:1,31'], 'lease_start' => ['nullable', 'date'], 'lease_end' => ['nullable', 'date', 'after:lease_start'],
            'escalation_percent' => ['nullable', 'numeric', 'between:0,100'],
            'letting_fee_type' => ['sometimes', Rule::in(['percent', 'months', 'amount'])], 'letting_fee_value' => ['sometimes', 'numeric', 'min:0'],
            'management_fee_percent' => ['sometimes', 'numeric', 'between:0,100'], 'fees_vatable' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
    }

    private function row(Rental $r): array
    {
        return ['id' => $r->id, 'reference' => $r->reference, 'title' => $r->title(), 'property_address' => $r->property_address, 'unit' => $r->unit,
            'status' => $r->status, 'lost_reason' => $r->lost_reason, 'stage_id' => $r->rental_stage_id, 'stage' => $r->stage?->name, 'stage_color' => $r->stage?->color_hex,
            'agent' => $r->agent?->user?->name, 'agent_id' => $r->agent_id, 'landlord' => $r->landlord_name, 'tenant' => $r->tenant_name,
            'monthly_rent' => $r->monthly_rent, 'deposit' => $r->deposit, 'mandate_type' => $r->mandate_type,
            'lease_start' => $r->lease_start?->toDateString(), 'lease_end' => $r->lease_end?->toDateString(),
            'days_in_stage' => $r->stage_entered_at ? (int) $r->stage_entered_at->diffInDays(now()) : 0, 'updated_at' => $r->updated_at?->toIso8601String()];
    }
}
