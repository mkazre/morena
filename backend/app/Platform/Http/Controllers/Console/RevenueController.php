<?php

namespace App\Platform\Http\Controllers\Console;

use App\Platform\Billing\Billing;
use App\Platform\Models\Invoice;
use App\Platform\Models\Payment;
use App\Platform\Models\Plan;
use App\Platform\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Invoices, payments, collections and packages. */
class RevenueController extends Base
{
    public function invoices(Request $request)
    {
        $q = trim((string) $request->query('q'));
        $sum = fn ($x) => $x->sum('total_cents') / 100;

        return ['data' => Invoice::with('tenant:id,name,slug')->when($request->query('status'), fn ($x, $s) => $x->where('status', $s))
            ->when($q !== '', fn ($x) => $x->where(fn ($w) => $w->where('number', 'like', "%$q%")->orWhere('description', 'like', "%$q%")->orWhereHas('tenant', fn ($t) => $t->where('name', 'like', "%$q%"))))
            ->latest('id')->limit(1000)->get()->map(fn ($i) => $i->toApi() + ['tenant' => $i->tenant?->only(['id', 'name', 'slug'])]),
            'totals' => ['open' => $sum(Invoice::where('status', 'open')), 'open_count' => Invoice::where('status', 'open')->count(),
                'paid_month' => $sum(Invoice::where('status', 'paid')->where('paid_at', '>=', now()->startOfMonth())), 'paid_year' => $sum(Invoice::where('status', 'paid')->where('paid_at', '>=', now()->startOfYear())),
                'vat_month' => Invoice::where('status', 'paid')->where('paid_at', '>=', now()->startOfMonth())->sum('vat_cents') / 100]];
    }

    /** The printable tax invoice, as the agency sees it. */
    public function invoice(int $id)
    {
        $inv = Invoice::with('tenant')->findOrFail($id);
        abort_unless($inv->tenant, 404);

        return response()->view('platform.invoice', ['invoice' => $inv, 'tenant' => $inv->tenant]);
    }

    public function payments(Request $request)
    {
        return ['data' => Payment::with('tenant:id,name', 'invoice:id,number')->when($request->query('status'), fn ($x, $s) => $x->where('status', $s))->latest('id')->limit(1000)->get()
            ->map(fn ($p) => $p->only(['id', 'reference', 'method', 'status', 'message', 'pf_payment_id']) + ['amount' => $p->amount_cents / 100, 'tenant' => $p->tenant?->only(['id', 'name']),
                'invoice' => $p->invoice?->number, 'at' => self::iso($p->created_at)])];
    }

    /** Everyone who owes us, what happens next and when. */
    public function collections(Billing $billing)
    {
        $cfg = config('platform.billing');

        return ['data' => Tenant::with('plan:id,name')->whereIn('status', ['past_due', 'suspended', 'locked'])->orderBy('past_due_since')->get()->map(function ($t) use ($billing, $cfg) {
            $inv = $billing->openInvoice($t);
            $days = $t->past_due_since ? (int) $t->past_due_since->copy()->startOfDay()->diffInDays(now()->startOfDay()) : 0;
            $next = collect([['Card tried again', collect($cfg['retry_days'])->first(fn ($d) => $d > $days)], ['Read-only', $cfg['suspend_after_days']], ['Locked', $cfg['lock_after_days']], ['Cancelled', $cfg['cancel_after_days']]])
                ->filter(fn ($s) => $s[1] !== null && $s[1] > $days)->sortBy(1)->first();

            return ['id' => $t->id, 'name' => $t->name, 'email' => $t->email, 'mobile' => $t->data['mobile'] ?? null, 'plan' => $t->plan?->name, 'status' => $t->status, 'days' => $days, 'card' => (bool) $t->payfast_token,
                'invoice' => $inv?->toApi(), 'pay_link' => $inv ? $billing->payLink($inv) : null, 'next' => $next ? ['what' => $next[0], 'in_days' => $next[1] - $days] : null,
                'last_attempt' => ($p = Payment::where('tenant_id', $t->id)->latest('id')->first()) ? ['status' => $p->status, 'message' => $p->message, 'at' => self::iso($p->created_at)] : null];
        })];
    }

    // ---- packages ---------------------------------------------------------------------------------

    public function plans()
    {
        $tenants = Tenant::with('plan')->get();

        return ['data' => Plan::orderBy('sort')->get(), 'modules' => collect(config('modules'))->map(fn ($m, $k) => ['key' => $k, 'label' => $m['label'], 'about' => $m['about'] ?? '', 'always' => (bool) ($m['always'] ?? false)])->values(),
            'limits' => Plan::LIMITS, 'in_use' => Tenant::select('plan_id', DB::raw('count(*) as n'))->groupBy('plan_id')->pluck('n', 'plan_id'),
            'mrr' => $tenants->whereIn('status', DashboardController::PAYING)->groupBy('plan_id')->map(fn ($g) => round($g->sum(fn ($t) => $t->monthlyCents()) / 100, 2))];
    }

    public function savePlan(Request $request, ?int $id = null)
    {
        $this->allow('plans');
        $d = $request->validate(['key' => [$id ? 'sometimes' : 'required', 'alpha_dash', 'max:40', Rule::unique('central.plans', 'key')->ignore($id)],
            'name' => ['required', 'string', 'max:80'], 'tagline' => ['nullable', 'string', 'max:190'],
            'price_monthly' => ['required', 'numeric', 'min:0'], 'price_annual' => ['required', 'numeric', 'min:0'], 'trial_days' => ['required', 'integer', 'between:0,90'],
            'modules' => ['array'], 'modules.*' => ['string'], 'limits' => ['array'], 'limits.*' => ['nullable', 'integer', 'min:0'], 'is_public' => ['boolean'], 'is_featured' => ['boolean'], 'sort' => ['integer']],
            ['key.unique' => 'Another package already uses that short name.']);
        if ($id) {
            unset($d['key']); // agencies and links refer to it
        }
        $d['price_monthly'] = (int) round($d['price_monthly'] * 100);
        $d['price_annual'] = (int) round($d['price_annual'] * 100);
        $d['limits'] = collect(Plan::LIMITS)->mapWithKeys(fn ($l, $k) => [$k => isset($d['limits'][$k]) ? (int) $d['limits'][$k] : null])->all();
        $d['modules'] = array_values(array_intersect($d['modules'] ?? [], array_merge(['*'], array_keys(config('modules')))));
        $plan = $id ? tap(Plan::findOrFail($id))->update($d) : Plan::create($d + ['sort' => (int) Plan::max('sort') + 1]);
        if ($plan->is_featured) {
            Plan::where('id', '!=', $plan->id)->update(['is_featured' => false]);
        }
        $this->audit('plan', 'Package '.$plan->name.($id ? ' changed' : ' created'));

        return $plan->fresh();
    }

    public function deletePlan(int $id)
    {
        $this->allow('plans');
        $plan = Plan::findOrFail($id);
        abort_if(Tenant::withTrashed()->where('plan_id', $id)->exists(), 422, 'Agencies are or were on this package, so it can’t be deleted. Hide it from the website instead.');
        $plan->delete();
        $this->audit('plan', 'Package '.$plan->name.' deleted');

        return ['ok' => true];
    }
}
