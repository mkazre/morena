<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Deal;
use App\Models\Lead;
use App\Models\Listing;
use App\Models\Setting;
use App\Services\Insights\Ai;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * POST /api/v1/ai/draft — the AI assistant: listing descriptions and social posts, WhatsApps, emails, and
 * "where does this stand / next best action" summaries for leads and deals. Agents only for their own records.
 */
class AssistantController extends Controller
{
    public function draft(Request $request, Ai $ai)
    {
        $d = $request->validate([
            'task' => ['required', Rule::in(array_keys(Ai::TASKS))],
            'subject' => ['required', Rule::in(['listing', 'lead', 'deal'])],
            'id' => ['required', 'integer'],
            'instructions' => ['nullable', 'string', 'max:500'],
        ]);
        $user = $request->user();
        $staffId = $user->staff?->id;
        $own = $user->hasRole('agent') && ! $user->hasAnyRole(['admin', 'branch_manager']);

        $facts = match ($d['subject']) {
            'listing' => $this->listing(Listing::findOrFail($d['id']), $own, $staffId),
            'lead' => $this->lead(Lead::findOrFail($d['id']), $own, $staffId),
            'deal' => $this->deal(Deal::with(['listing', 'stage'])->findOrFail($d['id']), $own, $staffId),
        };
        $text = $ai->draft($d['task'], $facts, $d['instructions'] ?? null, (string) Setting::current()->company_name, $user->name);
        abort_if($text === null, 422, $ai->lastError ?? 'The AI assistant could not write this.');

        return ['text' => $text, 'task' => $d['task']];
    }

    private function listing(Listing $l, bool $own, ?int $staffId): array
    {
        abort_if($own && $l->agent_id !== $staffId, 403, 'This listing belongs to another agent.');

        return array_filter(['what' => 'property listing', 'title' => $l->title, 'type' => $l->property_type, 'suburb' => $l->suburb, 'town' => $l->town,
            'asking_price' => $l->price ? 'R'.number_format((float) $l->price, 0, '.', ' ') : null, 'bedrooms' => $l->beds, 'bathrooms' => $l->baths,
            'floor_m2' => $l->floor_m2, 'land_m2' => $l->land_m2, 'status' => $l->status, 'notes' => $l->description ?? null], fn ($v) => $v !== null && $v !== '');
    }

    private function lead(Lead $l, bool $own, ?int $staffId): array
    {
        abort_if($own && $l->assigned_agent_id !== $staffId, 403, 'This lead belongs to another agent.');

        return array_filter(['what' => 'buyer or seller lead', 'name' => $l->name, 'first_name' => strtok((string) $l->name, ' '), 'source' => $l->source,
            'status' => $l->status, 'interested_in' => $l->interest_description,
            'days_since_enquiry' => $l->created_at?->diffInDays(now()) !== null ? (int) $l->created_at->diffInDays(now()) : null], fn ($v) => $v !== null && $v !== '');
    }

    private function deal(Deal $d, bool $own, ?int $staffId): array
    {
        abort_if($own && ! in_array($staffId, [$d->listing_agent_id, $d->selling_agent_id], true), 403, 'This deal belongs to another agent.');

        return array_filter(['what' => 'property sale (deal)', 'property' => $d->property_title, 'sale_value' => $d->sale_value ? 'R'.number_format((float) $d->sale_value, 0, '.', ' ') : null,
            'stage' => $d->stage?->name, 'buyer' => $d->buyer_name, 'seller' => $d->seller_name, 'bond_required' => $d->bond_required ? 'yes' : null,
            'last_update_days_ago' => $d->updated_at ? (int) $d->updated_at->diffInDays(now()) : null, 'status' => $d->status], fn ($v) => $v !== null && $v !== '');
    }
}
