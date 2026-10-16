<?php

namespace App\Services;

use App\Models\CommissionSetting;
use App\Models\Deal;
use App\Models\PipelineStage;
use App\Models\User;
use App\Services\Accounting\Automation;
use App\Services\Notifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DealService
{
    public function __construct(private CommissionService $commissions, private Automation $accounting) {}

    public function create(array $data, ?User $by): Deal
    {
        return DB::transaction(function () use ($data, $by) {
            $data['pipeline_stage_id'] ??= PipelineStage::ordered()->value('id');
            $data['commission_rate_percent'] ??= CommissionSetting::current()->base_rate_percent; // fixed on the deal from now on
            $deal = Deal::create($data);
            $deal->stageHistory()->create(['pipeline_stage_id' => $deal->pipeline_stage_id, 'entered_at' => now()]);
            $this->log($deal, $by, 'Deal created — R'.number_format((float) $deal->sale_value));
            $this->commissions->calculateForDeal($deal->fresh());
            rescue(fn () => app(ClientBook::class)->syncDeal($deal->fresh(['lead', 'seller', 'listing'])));

            return $deal;
        });
    }

    public function update(Deal $deal, array $data, ?User $by): Deal
    {
        return DB::transaction(function () use ($deal, $data, $by) {
            $newStage = $data['pipeline_stage_id'] ?? null;
            unset($data['pipeline_stage_id']);
            if (array_key_exists('commission_rate_percent', $data) && $data['commission_rate_percent'] === null) {
                unset($data['commission_rate_percent']); // blank keeps the agreed rate
            }
            $oldRate = $deal->rate();
            $deal->update($data);
            if (isset($data['commission_rate_percent']) && (float) $data['commission_rate_percent'] !== $oldRate) {
                $this->log($deal, $by, 'Commission rate changed from '.$oldRate.'% to '.(float) $data['commission_rate_percent'].'%');
            }
            if ($newStage && (int) $newStage !== $deal->pipeline_stage_id) {
                $this->moveTo($deal, PipelineStage::findOrFail($newStage), $by);
            }
            $this->afterChange($deal, $by);

            return $deal->fresh();
        });
    }

    /** POST /deals/{id}/advance-stage — move to the next stage by position. */
    public function advance(Deal $deal, ?User $by): Deal
    {
        $stages = PipelineStage::ordered()->get();
        $idx = $stages->search(fn ($s) => $s->id === $deal->pipeline_stage_id);
        $next = $stages->get($idx === false ? 0 : $idx + 1);
        if (! $next) {
            throw ValidationException::withMessages(['stage' => 'This deal is already at the final stage.']);
        }

        return DB::transaction(function () use ($deal, $next, $by) {
            $this->moveTo($deal, $next, $by);
            $this->afterChange($deal, $by);

            return $deal->fresh();
        });
    }

    private function moveTo(Deal $deal, PipelineStage $stage, ?User $by): void
    {
        $deal->stageHistory()->whereNull('exited_at')->update(['exited_at' => now()]);
        $deal->stageHistory()->create(['pipeline_stage_id' => $stage->id, 'entered_at' => now()]);

        $isFinal = PipelineStage::finalStage()?->id === $stage->id;
        $deal->update([
            'pipeline_stage_id' => $stage->id,
            'status' => $isFinal ? 'closed' : 'open',
            'closed_at' => $isFinal ? now() : null,
            'registration_date' => $isFinal ? ($deal->registration_date ?? now()->toDateString()) : $deal->registration_date,
        ]);
        if ($deal->listing) {
            $deal->listing->update(['status' => $isFinal ? 'sold' : 'under_offer']);
        }

        $this->log($deal, $by, 'Moved to '.$stage->name);
        $agents = \App\Models\Staff::whereIn('id', array_filter([$deal->selling_agent_id, $deal->listing_agent_id]))->pluck('user_id');
        app(Notifier::class)->send(\App\Models\User::whereIn('id', $agents)->get(), 'deal_stage', $deal->property_title.' → '.$stage->name,
            $by ? 'Moved by '.$by->name : null, '/sales/DealDetail.html?id='.$deal->id);
    }

    /** Recalculate commission; when the deal has just closed, raise the commission invoice in the books. */
    /** Recalculate commission and note on the deal when a custom commission rule starts or stops applying. */
    public function recalculate(Deal $deal, ?User $by): void
    {
        $before = $deal->commission()->value('deal_commission_rule_id');
        $c = $this->commissions->calculateForDeal($deal->fresh());
        if ($c && $c->deal_commission_rule_id !== $before && $c->status !== 'paid') {
            $rule = $c->deal_commission_rule_id ? \App\Models\DealCommissionRule::with('stage')->find($c->deal_commission_rule_id) : null;
            $this->log($deal, $by, $rule
                ? 'Custom commission applied from '.$rule->stage?->name.': '.$rule->label().' = R'.number_format($c->commission_amount, 2)
                : 'Commission back to the deal rate: R'.number_format($c->commission_amount, 2));
        }
    }

    private function afterChange(Deal $deal, ?User $by): void
    {
        $this->recalculate($deal, $by);
        $deal = $deal->fresh(['commission', 'seller', 'lead', 'listing']);
        rescue(fn () => app(ClientBook::class)->syncDeal($deal)); // buyer & seller into the client database
        if ($deal->status === 'closed') {
            $this->accounting->invoiceDealCommission($deal, $by);
        }
    }

    public function log(Deal $deal, ?User $by, string $text): void
    {
        $deal->activity()->create(['user_id' => $by?->id, 'text' => $text, 'created_at' => now()]);
    }
}
