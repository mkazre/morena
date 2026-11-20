<?php

namespace App\Http\Controllers;

use App\Models\Deal;
use App\Models\PipelineStage;
use App\Models\Setting;
use App\Models\Staff;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Sale progress for buyers and sellers: a private link (no sign-in) showing where the sale is — stages with dates,
 * expected and actual registration — and who to call. No prices, commission or other people's details.
 */
class TrackController extends Controller
{
    /** GET /api/v1/deals/{deal}/track — the link (made on first use). POST …/track/reset makes a new one. */
    public function link(Request $request, Deal $deal)
    {
        $this->canSee($request, $deal);
        if (! $deal->track_token) {
            $deal->forceFill(['track_token' => Str::random(32)])->save();
        }

        return ['url' => url('/track/'.$deal->track_token), 'views' => (int) $deal->track_views];
    }

    public function reset(Request $request, Deal $deal)
    {
        $this->canSee($request, $deal);
        $deal->forceFill(['track_token' => Str::random(32), 'track_views' => 0])->save();

        return ['url' => url('/track/'.$deal->track_token), 'views' => 0];
    }

    private function canSee(Request $request, Deal $deal): void
    {
        $u = $request->user();
        abort_if($u->hasRole('agent') && ! $u->hasAnyRole(['admin', 'branch_manager'])
            && ! in_array($u->staff?->id, [$deal->listing_agent_id, $deal->selling_agent_id], true), 403, 'This deal belongs to another agent.');
    }

    public function show(string $token)
    {
        $deal = Deal::where('track_token', $token)->firstOrFail();
        $deal->increment('track_views');
        $history = $deal->stageHistory()->orderBy('entered_at')->get()->keyBy('pipeline_stage_id');
        $stages = PipelineStage::orderBy('position')->get()->map(fn ($s) => [
            'name' => $s->name, 'done_on' => $history->get($s->id)?->entered_at,
            'state' => $s->id === $deal->pipeline_stage_id ? 'current' : ($s->position < ($deal->stage?->position ?? 0) ? 'done' : 'next'),
        ]);
        $agent = Staff::with('user')->find($deal->selling_agent_id ?: $deal->listing_agent_id);

        return view('track', ['deal' => $deal, 'stages' => $stages, 's' => Setting::current(), 'agent' => $agent,
            'lost' => $deal->status === 'lost', 'registered' => $deal->status === 'closed' || $deal->registration_date]);
    }
}
