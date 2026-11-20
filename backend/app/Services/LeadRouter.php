<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadRoutingRule;
use App\Models\Staff;
use Illuminate\Support\Facades\DB;

/**
 * New leads nobody was given (website, business card, valuation widget, imports…) go to an agent by the first
 * matching rule: round robin through the rule's agents, skipping anyone suspended. No rule matches → unassigned.
 */
class LeadRouter
{
    public function assign(Lead $lead): ?Staff
    {
        if ($lead->assigned_agent_id) {
            return null;
        }
        $rules = LeadRoutingRule::where('active', true)->orderBy('priority')->orderBy('id')->get();
        foreach ($rules as $rule) {
            if (! $rule->matches($lead)) {
                continue;
            }
            $agent = DB::transaction(function () use ($rule) {
                $rule = LeadRoutingRule::lockForUpdate()->find($rule->id);
                $ids = array_values($rule->agent_ids ?? []);
                $active = Staff::whereIn('id', $ids)->whereHas('user', fn ($u) => $u->where('status', 'active'))->pluck('id')->all();
                for ($i = 0; $i < count($ids); $i++) {
                    $pos = ($rule->turn + $i) % max(1, count($ids));
                    if (in_array($ids[$pos], $active, true)) {
                        $rule->update(['turn' => $pos + 1, 'assigned_count' => $rule->assigned_count + 1]);

                        return Staff::find($ids[$pos]);
                    }
                }

                return null;
            });
            if ($agent) {
                $lead->assigned_agent_id = $agent->id;

                return $agent;
            }
        }

        return null;
    }
}
