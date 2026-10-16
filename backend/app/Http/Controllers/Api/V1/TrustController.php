<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Rental;
use App\Services\Rentals\TrustService;
use Illuminate\Http\Request;

/** The rental trust account at a glance: is it balanced, what is held for whom, and the deposit interest run. */
class TrustController extends Controller
{
    public function __construct(private TrustService $trust) {}

    public function overview()
    {
        $rows = Rental::with('stage')->whereIn('status', ['open', 'active', 'ended'])
            ->where(fn ($q) => $q->whereNotNull('landlord_contact_id')->orWhereNotNull('tenant_contact_id'))
            ->orderBy('property_address')->get()->map(fn ($r) => ['id' => $r->id, 'reference' => $r->reference, 'title' => $r->title(), 'status' => $r->status,
                'landlord' => $r->landlord_name, 'tenant' => $r->tenant_name, 'monthly_rent' => $r->monthly_rent, 'mandate_type' => $r->mandate_type] + $this->trust->summary($r));

        return $this->trust->overview() + ['rentals' => $rows,
            'totals' => ['landlords' => round($rows->sum('landlord_balance'), 2), 'deposits' => round($rows->sum('deposit_held'), 2),
                'interest' => round($rows->sum('deposit_interest'), 2), 'arrears' => round($rows->sum('arrears'), 2),
                'fees_due' => round($rows->sum(fn ($r) => $r['fees_due']['total']), 2)]];
    }

    public function interest(Request $request)
    {
        $d = $request->validate(['date' => ['required', 'date'], 'amount' => ['required', 'numeric', 'min:0.01']]);

        return $this->trust->allocateInterest($d['date'], (float) $d['amount'], $request->user());
    }

    /** Bill this month's rent for every active managed lease now (the daily job does it automatically). */
    public function billAll()
    {
        return ['billed' => TrustService::billDueRent()];
    }
}
