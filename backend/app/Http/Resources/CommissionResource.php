<?php

namespace App\Http\Resources;

use App\Models\Commission;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Commission */
class CommissionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $viewer = $request->user()?->staff?->id;
        $coListed = $this->co_agent_id !== null;
        // Agents: only their own share — the gross, VAT, agency share and other agents' splits are hidden.
        $full = ! $request->user() || $request->user()->seesFullCommission();
        $hide = fn ($v) => $full ? $v : null;

        return [
            'id' => $this->id,
            'deal_id' => $this->deal_id,
            'property' => $this->deal->property_title,
            'co_listed' => $coListed,
            // Commission is payable on registration of transfer (deal closed).
            'deal_closed' => $this->deal->status === 'closed',
            'agent' => $this->agent?->user?->name,
            'sale_value' => $this->sale_value,
            'commission_amount' => $hide($this->commission_amount),
            'vat_amount' => $hide($this->vat_amount),
            'gross_amount' => $hide($this->grossAmount()),
            'agent_share' => $full ? $this->agent_share : ($this->agent_id === $viewer ? $this->agent_share : null),
            'co_agent' => $this->coAgent?->user?->name,
            'co_agent_share' => $hide($this->co_agent_share),
            'referral_fee_amount' => $hide($this->referral_fee_amount),
            'agency_share' => $hide($this->agency_share),
            'my_share' => $viewer ? $this->shareFor($viewer) : null,
            'tier' => $this->tier?->name,
            'status' => $this->status,
            'paid_at' => $this->paid_at?->toIso8601String(),
            // Paid so far (advances count before the deal registers). Gross, before tax.
            'paid_amount' => $full ? round((float) $this->payslips->sum('gross'), 2) : ($viewer ? round((float) $this->payslips->where('staff_id', $viewer)->sum('gross'), 2) : null),
            'my_paid' => $viewer ? round((float) $this->payslips->where('staff_id', $viewer)->sum('gross'), 2) : null,
            'stage' => $this->deal->stage?->name,
        ];
    }
}
