<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\DealResource;
use App\Models\CommissionSetting;
use App\Models\Deal;
use App\Models\PipelineStage;
use App\Services\DealService;
use App\Support\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DealController extends Controller
{
    public function __construct(private DealService $deals) {}

    public static function scoped(Request $request): Builder
    {
        $user = $request->user();
        $q = Scope::apply(Deal::query(), $user, fn ($q, $id) => $q->forAgent($id));

        return Scope::filters($q, $request, $user, fn ($q, $id) => $q->forAgent($id));
    }

    public function index(Request $request)
    {
        $q = self::scoped($request)
            ->with(['stage', 'sellingAgent.user', 'listingAgent.user', 'commission', 'stageHistory'])
            ->when($request->filled('stage_id'), fn ($q) => $q->where('pipeline_stage_id', $request->integer('stage_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('search'), fn ($q) => $q->search(trim((string) $request->string('search'))))
            ->latest('updated_at');

        return DealResource::collection($q->paginate(min($request->integer('per_page', 50), 200)));
    }

    public function show(Request $request, Deal $deal)
    {
        $this->authorizeDeal($request, $deal);
        $deal->load(['stage', 'listing', 'listingAgent.user', 'sellingAgent.user', 'commission.tier', 'activity', 'documents.category', 'stageHistory']);

        $stages = PipelineStage::ordered()->with('documentTemplates')->get();
        $currentIdx = $stages->search(fn ($s) => $s->id === $deal->pipeline_stage_id);
        $c = $deal->commission;
        $settings = CommissionSetting::current();
        $full = $request->user()->seesFullCommission();

        // Required docs = templates attached to every stage reached so far; "received" when a
        // document filed against this deal carries the template's name.
        $required = $stages->take($currentIdx + 1)->flatMap->documentTemplates->unique('id')->values()
            ->map(function ($t) use ($deal) {
                $doc = $deal->documents->sortByDesc('id')->first(fn ($d) => str_contains(mb_strtolower($d->name), mb_strtolower($t->name)));

                return ['name' => $t->name, 'received' => (bool) $doc, 'document_id' => $doc?->id,
                    'download_url' => $doc ? '/api/v1/documents/'.$doc->id.'/download' : null,
                    'template_url' => $t->current_version_id ? '/api/v1/document-templates/'.$t->id.'/download' : null];
            });

        return [
            'deal' => new DealResource($deal),
            'listing' => $deal->listing ? [
                'id' => $deal->listing->id,
                'suburb' => $deal->listing->suburb,
                'beds' => $deal->listing->beds,
                'baths' => $deal->listing->baths,
                'listed_at' => $deal->listing->listed_at?->toDateString(),
            ] : null,
            'buyer_name' => $deal->buyer_name,
            'seller_name' => $deal->seller_name,
            'buyer_type' => $deal->buyer_type, 'buyer_id_number' => $deal->buyer_id_number,
            'seller_type' => $deal->seller_type, 'seller_id_number' => $deal->seller_id_number,
            'buyer_phone' => $deal->buyer_phone ?: $deal->lead?->phone, 'buyer_email' => $deal->buyer_email ?: $deal->lead?->email,
            'seller_phone' => $deal->seller_phone ?: $deal->seller?->phone, 'seller_email' => $deal->seller_email ?: $deal->seller?->email,
            'attorneys' => collect(['transfer', 'bond'])->mapWithKeys(fn ($a) => [$a => [
                'firm' => $deal->{$a.'_attorney_firm'}, 'contact' => $deal->{$a.'_attorney_contact'},
                'phone' => $deal->{$a.'_attorney_phone'}, 'email' => $deal->{$a.'_attorney_email'},
            ]]),
            'registration_date' => $deal->registration_date?->toDateString(),
            'commission_rate_percent' => $deal->rate(),
            'listing_agent' => $deal->listingAgent?->user?->name,
            'selling_agent' => $deal->sellingAgent?->user?->name,
            'mandate_type' => $deal->mandate_type,
            'bond_required' => $deal->bond_required,
            'bond_ltv_percent' => $deal->bond_ltv_percent,
            'lost_reason' => $deal->lost_reason,
            'stages' => $stages->map(fn ($s, $i) => [
                'id' => $s->id, 'name' => $s->name,
                'done' => $i < $currentIdx, 'active' => $i === $currentIdx,
            ]),
            'is_final_stage' => $currentIdx === $stages->count() - 1,
            // When the deal started and first reached each stage (editable: Pipeline dates).
            'started_on' => $deal->created_at?->toDateString(),
            'stage_dates' => $deal->stageHistory->groupBy('pipeline_stage_id')->map(fn ($h) => $h->min('entered_at')?->toDateString()),
            'can_edit_dates' => $request->user()->hasAnyRole(['admin', 'branch_manager']),
            'activity' => $deal->activity->take(20)->map(fn ($a) => ['text' => $a->text, 'at' => $a->created_at->toIso8601String()]),
            'commission' => $c && ! $full ? $this->myCommission($c, $deal, $request) : ($c ? [
                'rate_percent' => $deal->sale_value > 0 ? round($c->commission_amount / $deal->sale_value * 100, 2) : $deal->rate(),
                'vat_rate_percent' => $c->vat_amount > 0 ? $settings->vat_rate : 0,
                'commission_amount' => $c->commission_amount,
                'vat_amount' => $c->vat_amount,
                'tier' => $c->tier?->name,
                'agent_split_percent' => $c->agent_split_percent ?? $c->tier?->agent_split_percent,
                'agent_share' => $c->agent_share + $c->co_agent_share,
                'referral_fee_amount' => $c->referral_fee_amount,
                'agency_share' => $c->agency_share,
                'status' => $c->status,
                'custom_rule_id' => $c->deal_commission_rule_id,
                'id' => $c->id,
                // Advances / bridging and payouts already made on this deal (gross, before tax).
                'paid_total' => round((float) $c->payslips()->sum('gross'), 2),
                'outstanding' => round(max(($c->agent_share + $c->co_agent_share + $c->referral_fee_amount) - (float) $c->payslips()->sum('gross'), 0), 2),
                'payments' => $c->payslips()->with('staff.user')->orderBy('paid_on')->get()->map(fn ($p) => [
                    'id' => $p->id, 'number' => $p->number, 'kind' => $p->kind, 'kind_label' => \App\Models\CommissionPayslip::KINDS[$p->kind],
                    'paid_on' => $p->paid_on->toDateString(), 'name' => $p->staff?->user?->name, 'gross' => $p->gross, 'tax' => $p->tax, 'net' => $p->net,
                    'mine' => $p->staff_id === $request->user()->staff?->id,
                ])->filter(fn ($p) => $request->user()->hasAnyRole(['admin', 'finance', 'branch_manager']) || $p['mine'])->values(),
                'can_pay' => $request->user()->hasAnyRole(['admin', 'finance']) && $c->status !== 'paid',
            ] : null),
            // Custom commission rules: each applies once the deal reaches its stage; the furthest one reached wins.
            'commission_rules' => $deal->commissionRules()->with('stage')->get()->sortBy(fn ($r) => $r->stage?->position)->values()->map(fn ($r) => [
                'id' => $r->id, 'stage_id' => $r->pipeline_stage_id, 'stage' => $r->stage?->name, 'type' => $r->type, 'value' => $r->value,
                'agent_split_percent' => $r->agent_split_percent, 'note' => $r->note, 'label' => $r->label(),
                'commission' => $full ? $r->commissionFor((float) $deal->sale_value) : null,
                'reached' => $r->stage && $r->stage->position <= ($deal->stage?->position ?? -1), 'active' => $c?->deal_commission_rule_id === $r->id,
            ]),
            'can_set_commission_rules' => $request->user()->hasAnyRole(['admin', 'branch_manager']),
            'required_documents' => $required,
            // Every file uploaded against this deal (view / download), newest first.
            'documents' => $deal->documents->sortByDesc('id')->values()->map(fn ($d) => [
                'id' => $d->id, 'name' => $d->name, 'category' => $d->category?->name, 'version' => $d->version,
                'type' => strtoupper(pathinfo((string) $d->file_path, PATHINFO_EXTENSION)) ?: 'FILE', 'size' => $d->size_bytes,
                'uploaded_at' => $d->created_at?->toIso8601String(), 'download_url' => '/api/v1/documents/'.$d->id.'/download',
                'view_url' => '/api/v1/documents/'.$d->id.'/download?inline=1',
            ]),
        ];
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $user = $request->user();
        if ($user->hasRole('agent')) {
            $data['selling_agent_id'] ??= $user->staff->id;
            $data['listing_agent_id'] ??= $user->staff->id;
        }
        $data['branch_id'] ??= $user->staff?->branch_id ?? $user->branch_id;

        $deal = $this->deals->create($data, $user);

        return new DealResource($deal->load(['stage', 'sellingAgent.user', 'listingAgent.user', 'commission']));
    }

    public function update(Request $request, Deal $deal)
    {
        $this->authorizeDeal($request, $deal);
        $data = $this->validated($request, partial: true);
        if ($request->user()->hasRole('agent')) {
            // Agents can work their deals but not reassign them.
            unset($data['listing_agent_id'], $data['selling_agent_id'], $data['referral_agent_id'], $data['branch_id']);
        }
        if (($data['status'] ?? null) === 'lost') {
            $request->validate(['lost_reason' => ['required']]);
        }
        $deal = $this->deals->update($deal, $data, $request->user());

        return new DealResource($deal->load(['stage', 'sellingAgent.user', 'listingAgent.user', 'commission']));
    }

    public function advance(Request $request, Deal $deal)
    {
        $this->authorizeDeal($request, $deal);
        $deal = $this->deals->advance($deal, $request->user());

        return new DealResource($deal->load(['stage', 'sellingAgent.user', 'listingAgent.user', 'commission']));
    }

    /** PUT /deals/{id}/timeline {started_on, stages: {stage_id: date|null}} — back-date / correct pipeline dates (admin, branch manager). */
    public function timeline(Request $request, Deal $deal)
    {
        $this->authorizeDeal($request, $deal);
        abort_unless($request->user()->hasAnyRole(['admin', 'branch_manager']), 403, 'Only an administrator or branch manager can change pipeline dates.');
        $d = $request->validate(['started_on' => ['nullable', 'date', 'before_or_equal:today'], 'stages' => ['required', 'array'], 'stages.*' => ['nullable', 'date', 'before_or_equal:today']]);
        $this->deals->setTimeline($deal, $d['started_on'] ?? null, $d['stages'], $request->user());

        return $this->show($request, $deal->fresh());
    }

    /**
     * POST /deals/import (CSV) — load historical deals with their dates. Columns (headings matched loosely):
     * property, price, commission % (rate), stage (current, optional), started, seller, seller id, seller phone, seller email,
     * buyer, buyer id, buyer phone, buyer email, agent email (selling), listing agent email, status (open/lost),
     * and one column per pipeline stage named exactly like the stage holding the date it was reached.
     */
    public function import(Request $request)
    {
        abort_unless($request->user()->hasAnyRole(['admin', 'branch_manager']), 403, 'Only an administrator or branch manager can import deals.');
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:10240']]);
        @set_time_limit(300);
        $rows = \App\Support\Csv::rows($request->file('file')->getRealPath());
        $rawHead = array_shift($rows) ?? [];
        $norm = fn ($h) => preg_replace('/\s+/', ' ', strtolower(trim(preg_replace('/[^a-z0-9%\/ ]/i', ' ', (string) $h))));
        $head = array_map($norm, $rawHead);
        $col = fn (array $names) => collect($names)->map(fn ($n) => array_search($n, $head, true))->first(fn ($i) => $i !== false);
        $stages = PipelineStage::ordered()->get();
        $stageCols = $stages->mapWithKeys(fn ($s) => [$s->id => array_search($norm($s->name), $head, true)])->filter(fn ($i) => $i !== false);
        $idx = ['property' => $col(['property', 'property title', 'address', 'deal']), 'price' => $col(['price', 'sale value', 'selling price', 'sale price', 'value']),
            'rate' => $col(['commission %', 'commission', 'rate', 'commission rate', 'commission percent']), 'stage' => $col(['stage', 'current stage']),
            'started' => $col(['started', 'start date', 'date started', 'created']), 'status' => $col(['status']),
            'seller' => $col(['seller', 'seller name']), 'seller_id' => $col(['seller id', 'seller id number', 'seller registration']), 'seller_phone' => $col(['seller phone']), 'seller_email' => $col(['seller email']),
            'buyer' => $col(['buyer', 'buyer name']), 'buyer_id' => $col(['buyer id', 'buyer id number', 'buyer registration']), 'buyer_phone' => $col(['buyer phone']), 'buyer_email' => $col(['buyer email']),
            'agent' => $col(['agent email', 'selling agent email', 'agent']), 'lister' => $col(['listing agent email', 'listing agent']),
            'registered' => $col(['registration date', 'registered'])];
        abort_if($idx['property'] === null || $idx['price'] === null, 422, 'The file needs at least "property" and "price" columns.');
        $agents = \App\Models\Staff::with('user')->get();
        $findAgent = fn ($v) => $v ? $agents->first(fn ($s) => strcasecmp($s->user->email, trim($v)) === 0 || strcasecmp($s->user->name, trim($v)) === 0) : null;
        $date = fn ($v) => trim((string) $v) === '' ? null : rescue(fn () => \Carbon\Carbon::parse(str_replace('/', '-', trim($v)))->toDateString(), null, false);
        $created = 0;
        $errors = [];
        foreach ($rows as $n => $r) {
            $get = fn ($k) => $idx[$k] !== null ? trim((string) ($r[$idx[$k]] ?? '')) : '';
            if ($get('property') === '') {
                continue;
            }
            try {
                DB::transaction(function () use ($get, $r, $stages, $stageCols, $findAgent, $date, $request) {
                    $dates = $stageCols->map(fn ($i) => $date($r[$i] ?? ''))->filter()->all();
                    if (! $dates && $get('stage')) { // only a current stage given: date it on the start date
                        $st = $stages->first(fn ($s) => strcasecmp($s->name, $get('stage')) === 0);
                        abort_unless($st, 422, 'unknown stage "'.$get('stage').'"');
                        $dates = [$st->id => $date($get('started')) ?? now()->toDateString()];
                    }
                    $dates = $dates ?: [$stages->first()->id => $date($get('started')) ?? now()->toDateString()];
                    $type = fn ($id, $name) => preg_match('/trust/i', $name) ? 'trust' : (preg_match('/\(pty\)|ltd|cc\b|inc\b|company/i', $name) ? 'company' : 'individual');
                    $selling = $findAgent($get('agent'));
                    $deal = Deal::create([
                        'property_title' => $get('property'), 'sale_value' => (float) preg_replace('/[^\d.]/', '', $get('price')),
                        'commission_rate_percent' => $get('rate') !== '' ? (float) preg_replace('/[^\d.,]/', '', str_replace(',', '.', $get('rate'))) : \App\Models\CommissionSetting::current()->base_rate_percent,
                        'pipeline_stage_id' => array_key_first($dates), 'selling_agent_id' => $selling?->id, 'listing_agent_id' => $findAgent($get('lister'))?->id ?? $selling?->id,
                        'branch_id' => $selling?->branch_id ?? $request->user()->branch_id,
                        'seller_name' => $get('seller') ?: null, 'seller_type' => $type($get('seller_id'), $get('seller')), 'seller_id_number' => $get('seller_id') ?: null,
                        'seller_phone' => $get('seller_phone') ?: null, 'seller_email' => filter_var($get('seller_email'), FILTER_VALIDATE_EMAIL) ?: null,
                        'buyer_name' => $get('buyer') ?: null, 'buyer_type' => $type($get('buyer_id'), $get('buyer')), 'buyer_id_number' => $get('buyer_id') ?: null,
                        'buyer_phone' => $get('buyer_phone') ?: null, 'buyer_email' => filter_var($get('buyer_email'), FILTER_VALIDATE_EMAIL) ?: null,
                        'registration_date' => $date($get('registered')),
                        'status' => strtolower($get('status')) === 'lost' ? 'lost' : 'open', 'lost_reason' => strtolower($get('status')) === 'lost' ? 'buyer_withdrew' : null,
                    ]);
                    $this->deals->setTimeline($deal, $date($get('started')), $dates, $request->user());
                });
                $created++;
            } catch (\Throwable $e) {
                $errors[] = ['row' => $n + 2, 'property' => $get('property'), 'reason' => $e instanceof \Illuminate\Validation\ValidationException ? collect($e->errors())->flatten()->first() : $e->getMessage()];
            }
        }

        return ['created' => $created, 'skipped' => $errors, 'stage_columns' => $stages->filter(fn ($s) => $stageCols->has($s->id))->pluck('name')->values()];
    }

    /** GET /deals/import-template — sample CSV with every stage as a date column. */
    public function importTemplate()
    {
        $stages = PipelineStage::ordered()->pluck('name')->all();
        $head = array_merge(['property', 'price', 'commission %', 'started', 'seller', 'seller id', 'seller phone', 'seller email', 'buyer', 'buyer id', 'buyer phone', 'buyer email', 'agent email', 'listing agent email', 'status', 'registration date'], $stages);
        $example = array_merge(['12 Oak Ave, Akasia', '1850000', '7', '2025-03-02', 'Mokoena Family Trust', 'IT 1234/2015', '082 000 0001', '', 'Sipho Dlamini', '8001015009087', '082 000 0002', '', '', '', 'open', ''],
            array_map(fn ($i) => $i < 6 ? \Carbon\Carbon::parse('2025-03-02')->addDays($i * 9)->toDateString() : '', array_keys($stages)));
        $csv = implode("\r\n", array_map(fn ($row) => implode(',', array_map(fn ($v) => preg_match('/[",]/', $v) ? '"'.str_replace('"', '""', $v).'"' : $v, $row)), [$head, $example]));

        return response("\xEF\xBB\xBF".$csv, 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="deals-import-template.csv"']);
    }

    /** POST /deals/{id}/commission-rules {pipeline_stage_id, type: percent|amount, value, agent_split_percent?, note?} (admin / branch manager) */
    public function saveCommissionRule(Request $request, Deal $deal)
    {
        $this->authorizeDeal($request, $deal);
        abort_unless($request->user()->hasAnyRole(['admin', 'branch_manager']), 403, 'Only an administrator or branch manager can set a custom commission.');
        abort_if($deal->commission?->status === 'paid', 422, 'This commission has already been paid — it can no longer change.');
        $d = $request->validate([
            'pipeline_stage_id' => ['required', 'exists:pipeline_stages,id'],
            'type' => ['required', Rule::in(['percent', 'amount'])],
            'value' => ['required', 'numeric', 'min:0', $request->input('type') === 'percent' ? 'max:20' : 'max:100000000'],
            'agent_split_percent' => ['nullable', 'numeric', 'between:0,100'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $rule = $deal->commissionRules()->updateOrCreate(['pipeline_stage_id' => $d['pipeline_stage_id']], $d + ['created_by' => $request->user()->id]);
        $this->deals->log($deal, $request->user(), 'Custom commission set from '.$rule->stage->name.': '.$rule->label().($rule->note ? ' — '.$rule->note : ''));
        $this->deals->recalculate($deal->fresh(), $request->user());

        return $this->show($request, $deal->fresh());
    }

    public function deleteCommissionRule(Request $request, Deal $deal, \App\Models\DealCommissionRule $rule)
    {
        $this->authorizeDeal($request, $deal);
        abort_unless($request->user()->hasAnyRole(['admin', 'branch_manager']), 403, 'Only an administrator or branch manager can change a custom commission.');
        abort_unless($rule->deal_id === $deal->id, 404);
        abort_if($deal->commission?->status === 'paid', 422, 'This commission has already been paid — it can no longer change.');
        $this->deals->log($deal, $request->user(), 'Custom commission from '.$rule->stage?->name.' removed');
        $rule->delete();
        $this->deals->recalculate($deal->fresh(), $request->user());

        return $this->show($request, $deal->fresh());
    }

    private function authorizeDeal(Request $request, Deal $deal): void
    {
        abort_unless(self::scoped($request)->whereKey($deal->id)->exists(), 404);
    }

    private function validated(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'property_title' => [$req, 'string', 'max:255'],
            'sale_value' => [$req, 'numeric', 'min:0'],
            'pipeline_stage_id' => ['sometimes', 'exists:pipeline_stages,id'],
            'listing_id' => ['nullable', 'exists:listings,id'],
            'lead_id' => ['nullable', 'exists:leads,id'],
            'branch_id' => ['nullable', 'exists:branches,id'],
            'listing_agent_id' => ['nullable', 'exists:staff,id'],
            'selling_agent_id' => ['nullable', 'exists:staff,id'],
            'referral_agent_id' => ['nullable', 'exists:staff,id'],
            'co_listing_split_percent' => ['nullable', 'numeric', 'between:0,100'],
            'commission_rate_percent' => ['nullable', 'numeric', 'between:0,20'],
            'buyer_name' => ['nullable', 'string', 'max:255'],
            'seller_name' => ['nullable', 'string', 'max:255'],
            'buyer_type' => ['sometimes', Rule::in(['individual', 'company', 'trust'])],
            'seller_type' => ['sometimes', Rule::in(['individual', 'company', 'trust'])],
            'buyer_id_number' => ['nullable', 'string', 'max:30'], 'seller_id_number' => ['nullable', 'string', 'max:30'],
            'buyer_phone' => ['nullable', 'string', 'max:30'], 'seller_phone' => ['nullable', 'string', 'max:30'],
            'buyer_email' => ['nullable', 'email', 'max:255'], 'seller_email' => ['nullable', 'email', 'max:255'],
            'transfer_attorney_firm' => ['nullable', 'string', 'max:255'], 'transfer_attorney_contact' => ['nullable', 'string', 'max:255'],
            'transfer_attorney_phone' => ['nullable', 'string', 'max:30'], 'transfer_attorney_email' => ['nullable', 'email', 'max:255'],
            'bond_attorney_firm' => ['nullable', 'string', 'max:255'], 'bond_attorney_contact' => ['nullable', 'string', 'max:255'],
            'bond_attorney_phone' => ['nullable', 'string', 'max:30'], 'bond_attorney_email' => ['nullable', 'email', 'max:255'],
            'registration_date' => ['nullable', 'date'],
            'mandate_type' => ['sometimes', Rule::in(['sole', 'open'])],
            'bond_required' => ['sometimes', 'boolean'],
            'bond_ltv_percent' => ['nullable', 'integer', 'between:0,100'],
            'expected_close_date' => ['nullable', 'date'],
            'status' => ['sometimes', Rule::in(['open', 'lost'])],
            'lost_reason' => ['nullable', Rule::in(['bond_declined', 'price_disagreement', 'buyer_withdrew', 'chose_another_property', 'seller_withdrew_mandate'])],
        ]);
    }

    /** An agent's view of a deal's commission: their own share and payments only — no gross, VAT, agency or other agents' shares. */
    private function myCommission(\App\Models\Commission $c, Deal $deal, Request $request): array
    {
        $me = $request->user()->staff?->id ?? 0;
        $mine = $c->payslips()->where('staff_id', $me)->orderBy('paid_on')->get();
        $share = round($c->shareFor($me), 2);
        $paid = round((float) $mine->sum('gross'), 2);

        return [
            'mine_only' => true, 'id' => $c->id, 'status' => $c->status, 'rate_percent' => $deal->rate(),
            'my_share' => $share, 'paid_total' => $paid, 'outstanding' => round(max($share - $paid, 0), 2),
            'my_split_percent' => $c->agent_id === $me ? ($c->agent_split_percent ?? $c->tier?->agent_split_percent) : null,
            'role' => match (true) { $c->agent_id === $me => 'Selling / listing agent', $c->co_agent_id === $me => 'Co-agent', $c->referral_agent_id === $me => 'Referral', default => null },
            // Kept for older app versions, which read these keys: only the agent's own share is filled in.
            'commission_amount' => null, 'vat_amount' => null, 'agency_share' => null, 'referral_fee_amount' => null, 'agent_share' => $share, 'tier' => null,
            'payments' => $mine->map(fn ($p) => ['id' => $p->id, 'number' => $p->number, 'kind' => $p->kind, 'kind_label' => \App\Models\CommissionPayslip::KINDS[$p->kind],
                'paid_on' => $p->paid_on->toDateString(), 'name' => $request->user()->name, 'gross' => $p->gross, 'tax' => $p->tax, 'net' => $p->net, 'mine' => true])->values(),
            'can_pay' => false,
        ];
    }
}
