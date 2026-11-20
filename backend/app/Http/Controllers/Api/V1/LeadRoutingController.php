<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\LeadRoutingRule;
use App\Models\Staff;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Sales → Lead routing (admins): which agent gets new, unassigned leads. */
class LeadRoutingController extends Controller
{
    public function index()
    {
        return [
            'data' => LeadRoutingRule::orderBy('priority')->orderBy('id')->get(),
            'sources' => Lead::SOURCES,
            'agents' => Staff::with('user:id,name,status')->where('department', 'sales')->get()
                ->map(fn ($s) => ['id' => $s->id, 'name' => $s->user?->name, 'active' => $s->user?->status === 'active'])->sortBy('name')->values(),
            'unassigned_7d' => Lead::whereNull('assigned_agent_id')->where('created_at', '>=', now()->subDays(7))->count(),
        ];
    }

    private function data(Request $request): array
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'priority' => ['nullable', 'integer', 'between:0,999'],
            'sources' => ['nullable', 'array'], 'sources.*' => [Rule::in(array_keys(Lead::SOURCES))],
            'areas' => ['nullable', 'array'], 'areas.*' => ['string', 'max:80'],
            'branch_id' => ['nullable', 'exists:branches,id'],
            'agent_ids' => ['required', 'array', 'min:1'], 'agent_ids.*' => ['integer', 'exists:staff,id'],
            'active' => ['boolean'],
        ]);
        $d['areas'] = array_values(array_filter(array_map('trim', $d['areas'] ?? []))) ?: null;
        $d['sources'] = ($d['sources'] ?? []) ?: null;
        $d['agent_ids'] = array_values(array_unique(array_map('intval', $d['agent_ids'])));

        return $d;
    }

    public function store(Request $request)
    {
        return LeadRoutingRule::create($this->data($request));
    }

    public function update(Request $request, LeadRoutingRule $rule)
    {
        $rule->update($this->data($request));

        return $rule;
    }

    public function destroy(LeadRoutingRule $rule)
    {
        $rule->delete();

        return response()->noContent();
    }
}
