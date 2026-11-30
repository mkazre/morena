<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Deal;
use App\Models\DealStageHistory;
use App\Models\PipelineStage;
use App\Models\Setting;
use App\Models\Staff;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Monthly top agents by gross commission (excl. VAT). A deal counts in the month it first reached the
 * qualifying stage (admin setting, default "Bond Approved") — so deals still in progress count once they're
 * past approval. Selling agents and listing agents are ranked separately.
 */
class TopAgentsController extends Controller
{
    public static function qualifyingStage(): ?PipelineStage
    {
        $id = Setting::current()->top_agents_stage_id;

        return ($id ? PipelineStage::find($id) : null)
            ?? PipelineStage::where('name', 'like', '%bond approved%')->orWhere('name', 'like', '%amount approved%')->first()
            ?? PipelineStage::where('name', 'like', '%offer accepted%')->first()
            ?? PipelineStage::ordered()->get()->last();
    }

    /** GET /top-agents?month=2026-10&branch_id= */
    public function index(Request $request)
    {
        $user = $request->user();
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->input('month')) ? $request->input('month') : now()->format('Y-m');
        [$from, $to] = [Carbon::parse($month.'-01')->startOfMonth(), Carbon::parse($month.'-01')->endOfMonth()];
        $stage = self::qualifyingStage();
        $branchId = $user->hasRole('branch_manager') ? $user->branch_id : ($request->integer('branch_id') ?: null);

        $deals = collect();
        if ($stage) {
            $qualifying = PipelineStage::where('position', '>=', $stage->position)->pluck('id');
            // When each deal first reached the qualifying stage or beyond.
            $firstReached = DealStageHistory::whereIn('pipeline_stage_id', $qualifying)->where('entered_at', '<=', $to)->selectRaw('deal_id, min(entered_at) as reached_at')->groupBy('deal_id')
                ->get()->filter(fn ($r) => Carbon::parse($r->reached_at)->between($from, $to))->pluck('reached_at', 'deal_id');
            $deals = Deal::with(['commission', 'stage'])->whereIn('id', $firstReached->keys())->where('status', '!=', 'lost')
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))->get()
                ->each(fn ($d) => $d->reached_at = $firstReached[$d->id]);
        }
        $gross = fn (Deal $d) => (float) ($d->commission?->commission_amount ?? round($d->sale_value * $d->rate() / 100, 2));
        $rank = function (string $col) use ($deals, $gross) {
            $staff = Staff::with(['user', 'branch'])->whereIn('id', $deals->pluck($col)->filter()->unique())->get()->keyBy('id');

            return $deals->filter(fn ($d) => $d->{$col})->groupBy($col)->map(fn ($g, $id) => [
                'staff_id' => (int) $id, 'name' => $staff[$id]?->user?->name ?? '—', 'branch' => $staff[$id]?->branch?->name,
                'gross_commission' => round($g->sum($gross), 2), 'deals' => $g->count(), 'volume' => round($g->sum(fn ($d) => (float) $d->sale_value), 2),
                'deal_list' => $g->sortByDesc($gross)->map(fn ($d) => ['id' => $d->id, 'property' => $d->property_title, 'commission' => $gross($d), 'stage' => $d->stage?->name,
                    'reached_at' => Carbon::parse($d->reached_at)->toDateString()])->values(),
            ])->sortByDesc('gross_commission')->values()->map(fn ($r, $i) => $r + ['rank' => $i + 1]);
        };
        $selling = $rank('selling_agent_id');
        $listing = $rank('listing_agent_id');

        return [
            'month' => $month, 'month_label' => $from->format('F Y'),
            'stage' => $stage ? ['id' => $stage->id, 'name' => $stage->name] : null,
            'stages' => PipelineStage::ordered()->get(['id', 'name'])->map(fn ($s) => ['id' => $s->id, 'name' => $s->name]),
            'can_configure' => $user->hasRole('admin'),
            'totals' => ['deals' => $deals->count(), 'gross_commission' => round($deals->sum($gross), 2), 'volume' => round($deals->sum(fn ($d) => (float) $d->sale_value), 2)],
            'selling' => $selling, 'listing' => $listing,
            'top_selling' => $selling->take(3)->values(), 'top_listing' => $listing->take(3)->values(),
        ];
    }

    /** PUT /top-agents/settings {stage_id} (admin) */
    public function saveSettings(Request $request)
    {
        $d = $request->validate(['stage_id' => ['required', 'exists:pipeline_stages,id']]);
        Setting::current()->update(['top_agents_stage_id' => $d['stage_id']]);

        return ['stage' => PipelineStage::find($d['stage_id'])->only(['id', 'name'])];
    }
}
