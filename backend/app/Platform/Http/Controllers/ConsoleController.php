<?php

namespace App\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Billing\Billing;
use App\Platform\Models\Invoice;
use App\Platform\Models\Payment;
use App\Platform\Models\Plan;
use App\Platform\Models\PlatformUser;
use App\Platform\Models\Tenant;
use App\Platform\Provisioner;
use App\Services\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/** Platform console API (central domain, our staff only, 2FA required). */
class ConsoleController extends Controller
{
    private function me(): PlatformUser
    {
        return Auth::guard('platform')->user();
    }

    private function allow(string $what): void
    {
        abort_unless($this->me()->can_($what), 403, 'Your console role cannot do that.');
    }

    // ---- sign in (password + authenticator code; first time: set up the authenticator) -------------

    public function login(Request $request)
    {
        $d = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string'], 'code' => ['nullable', 'string']]);
        $u = PlatformUser::where('email', strtolower($d['email']))->first();
        if (! $u || ! Hash::check($d['password'], $u->password)) {
            return response()->json(['message' => 'Email or password is wrong.'], 422);
        }
        $code = preg_replace('/\D/', '', (string) ($d['code'] ?? ''));
        if (! $u->two_factor_confirmed_at) {
            if (! $u->two_factor_secret) {
                $u->update(['two_factor_secret' => Totp::secret()]);
            }
            if ($code === '' || ! Totp::verify($u->two_factor_secret, $code)) {
                return response()->json(['needs_setup' => true, 'secret' => trim(chunk_split($u->two_factor_secret, 4, ' ')),
                    'uri' => Totp::uri($u->two_factor_secret, $u->email, config('platform.product_name').' Console'),
                    'message' => $code === '' ? 'Scan the code with your authenticator app, then enter the 6-digit code.' : 'That code is not right.'], $code === '' ? 200 : 422);
            }
            $u->update(['two_factor_confirmed_at' => now()]);
        } elseif ($code === '' || ! Totp::verify($u->two_factor_secret, $code)) {
            return response()->json(['needs_code' => true, 'message' => $code === '' ? 'Enter the code from your authenticator app.' : 'That code is not right.'], $code === '' ? 200 : 422);
        }
        Auth::guard('platform')->login($u);
        $request->session()->regenerate();
        $u->update(['last_login_at' => now()]);

        return ['ok' => true, 'user' => $u->only(['id', 'name', 'email', 'role'])];
    }

    public function logout(Request $request)
    {
        Auth::guard('platform')->logout();
        $request->session()->invalidate();

        return ['ok' => true];
    }

    public function whoami()
    {
        return ['user' => $this->me()->only(['id', 'name', 'email', 'role'])];
    }

    // ---- dashboard -----------------------------------------------------------------------------

    public function dashboard()
    {
        $paying = Tenant::with('plan')->whereIn('status', ['active', 'past_due', 'suspended'])->get();
        $mrr = $paying->sum(function ($t) {
            if (! $t->plan) {
                return 0;
            }
            $base = $t->billing_cycle === 'annual' ? $t->plan->price_annual / 12 : $t->plan->price_monthly;
            $addons = collect($t->addons ?? [])->sum(fn ($q, $k) => $q * (Billing::ADDON_PRICES[$k] ?? 0) * 100);

            return $base + $addons;
        });
        $months = collect(range(11, 0))->map(fn ($i) => now()->startOfMonth()->subMonths($i));
        $paid = Invoice::where('status', 'paid')->where('paid_at', '>=', $months->first())->get(['total_cents', 'paid_at']);

        return [
            'counts' => Tenant::select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status'),
            'mrr' => round($mrr / 100, 2), 'arpu' => $paying->count() ? round($mrr / 100 / $paying->count(), 2) : 0, 'paying' => $paying->count(),
            'signups_30d' => Tenant::where('created_at', '>=', now()->subDays(30))->count(),
            'cancelled_30d' => DB::connection('central')->table('tenant_events')->whereIn('type', ['cancelled', 'status.cancelled'])->where('created_at', '>=', now()->subDays(30))->count(),
            'open_invoices' => ['count' => Invoice::where('status', 'open')->count(), 'total' => Invoice::where('status', 'open')->sum('total_cents') / 100],
            'trials_ending' => Tenant::where('status', 'trialing')->whereBetween('trial_ends_at', [now(), now()->addDays(7)])->orderBy('trial_ends_at')->get(['id', 'name', 'slug', 'trial_ends_at']),
            'revenue' => $months->map(fn ($m) => ['month' => $m->format('M y'), 'total' => $paid->filter(fn ($i) => $i->paid_at->isSameMonth($m))->sum('total_cents') / 100]),
            'new_leads' => DB::connection('central')->table('platform_leads')->where('status', 'new')->count(),
        ];
    }

    // ---- agencies --------------------------------------------------------------------------------

    public function tenants(Request $request)
    {
        $q = trim((string) $request->query('q'));

        return ['data' => Tenant::with('plan:id,name,key')->when($request->query('status'), fn ($x, $s) => $x->where('status', $s))
            ->when($q !== '', fn ($x) => $x->where(fn ($w) => $w->where('name', 'like', "%$q%")->orWhere('slug', 'like', "%$q%")->orWhere('email', 'like', "%$q%")))
            ->latest()->limit(500)->get()->map(fn ($t) => [
                'id' => $t->id, 'name' => $t->name, 'slug' => $t->slug, 'host' => $t->host(), 'status' => $t->status, 'plan' => $t->plan?->name,
                'cycle' => $t->billing_cycle, 'email' => $t->email, 'created_at' => $t->created_at->toIso8601String(),
                'trial_ends_at' => $t->trial_ends_at?->toIso8601String(), 'next_billing_at' => $t->next_billing_at?->toIso8601String(),
                'storage_mb' => round(($t->usage['storage_bytes'] ?? 0) / 1024 ** 2, 1), 'card' => (bool) $t->payfast_token])];
    }

    public function tenant(string $id)
    {
        $t = Tenant::with('plan')->findOrFail($id);

        return ['tenant' => collect($t->toArray())->except(['data'])->merge(['host' => $t->host(), 'url' => $t->url(''), 'card' => (bool) $t->payfast_token,
            'admin_name' => $t->data['admin_name'] ?? null, 'mobile' => $t->data['mobile'] ?? null, 'agents' => $t->data['agents'] ?? null]),
            'events' => $t->events()->latest('id')->limit(100)->get(['type', 'message', 'created_at']),
            'invoices' => Invoice::where('tenant_id', $t->id)->latest('id')->get()->map->toApi(),
            'payments' => Payment::where('tenant_id', $t->id)->latest('id')->limit(50)->get(['id', 'reference', 'method', 'amount_cents', 'status', 'message', 'created_at']),
            'plans' => Plan::orderBy('sort')->get(['key', 'name'])];
    }

    /** Support actions on an agency; every one is written to its timeline. */
    public function action(Request $request, string $id, Billing $billing, Provisioner $provisioner)
    {
        $t = Tenant::findOrFail($id);
        $d = $request->validate(['action' => ['required', Rule::in(['suspend', 'unsuspend', 'extend_trial', 'set_plan', 'cancel', 'reactivate', 'void_invoice', 'retry_setup', 'set_addons'])],
            'days' => ['nullable', 'integer', 'between:1,365'], 'plan' => ['nullable', Rule::exists('central.plans', 'key')], 'cycle' => ['nullable', Rule::in(['monthly', 'annual'])],
            'invoice_id' => ['nullable', 'integer'], 'reason' => ['nullable', 'string', 'max:250'], 'addons' => ['nullable', 'array']]);
        $this->allow(in_array($d['action'], ['void_invoice', 'set_plan', 'set_addons'], true) ? 'billing' : 'support');
        $who = $this->me()->email;
        switch ($d['action']) {
            case 'suspend': $t->update(['status' => 'suspended']);
                break;
            case 'unsuspend':
            case 'reactivate': $t->update(['status' => $billing->openInvoice($t) ? 'past_due' : ($t->trial_ends_at?->isFuture() && ! $t->current_period_end ? 'trialing' : 'active'), 'past_due_since' => $billing->openInvoice($t) ? now() : null, 'cancel_at_period_end' => null]);
                break;
            case 'extend_trial': $t->update(['status' => 'trialing', 'trial_ends_at' => ($t->trial_ends_at && $t->trial_ends_at->isFuture() ? $t->trial_ends_at : now())->addDays($d['days'] ?? 7), 'past_due_since' => null]);
                Invoice::where('tenant_id', $t->id)->where('status', 'open')->update(['status' => 'void']);
                break;
            case 'set_plan': $t->update(['plan_id' => Plan::where('key', $d['plan'])->value('id'), 'billing_cycle' => $d['cycle'] ?? $t->billing_cycle]);
                break;
            case 'set_addons': $t->update(['addons' => array_filter(array_map('intval', $d['addons'] ?? []))]);
                break;
            case 'cancel': $t->update(['status' => 'cancelled']);
                break;
            case 'void_invoice': $inv = Invoice::where('tenant_id', $t->id)->findOrFail($d['invoice_id']);
                $inv->update(['status' => 'void']);
                if (! $billing->openInvoice($t) && in_array($t->status, ['past_due', 'suspended', 'locked'], true)) {
                    $t->update(['status' => 'active', 'past_due_since' => null]);
                }
                break;
            case 'retry_setup':
                try {
                    $provisioner->resume($t);
                } catch (Throwable $e) {
                    return response()->json(['message' => 'Set-up failed again: '.$e->getMessage()], 422);
                }
                break;
        }
        $t->log('console.'.$d['action'], trim(($d['reason'] ?? '').' — by '.$who, ' —'), array_filter(['days' => $d['days'] ?? null, 'plan' => $d['plan'] ?? null]));

        return $this->tenant($t->id);
    }

    /** Create a workspace by hand (e.g. after a sales call). */
    public function createTenant(Request $request, Provisioner $provisioner)
    {
        $this->allow('support');
        $d = $request->validate(['slug' => ['required', 'string'], 'name' => ['required', 'string', 'max:120'], 'email' => ['required', 'email'],
            'admin_name' => ['nullable', 'string', 'max:120'], 'plan' => ['required', Rule::exists('central.plans', 'key')], 'billing_cycle' => ['nullable', Rule::in(['monthly', 'annual'])]]);
        try {
            $t = $provisioner->provision($d);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $t->log('console.created', 'Created by '.$this->me()->email);

        return $this->tenant($t->id);
    }

    /** One-time, 60-second link that signs a support person into the agency as its first admin (logged on both sides). */
    public function impersonate(Request $request, string $id)
    {
        $this->allow('support');
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:250']])['reason'];
        $t = Tenant::whereIn('status', Tenant::OPEN)->findOrFail($id);
        $token = Str::random(48);
        DB::connection('central')->table('impersonations')->insert(['token_hash' => hash('sha256', $token), 'tenant_id' => $t->id,
            'platform_user_id' => $this->me()->id, 'reason' => $reason, 'expires_at' => now()->addSeconds(60), 'created_at' => now(), 'updated_at' => now()]);
        $t->log('console.impersonate', 'Support sign-in by '.$this->me()->email.': '.$reason);

        return ['url' => $t->url('platform-sso?token='.$token)];
    }

    // ---- packages, invoices, leads, console users ------------------------------------------------

    public function plans()
    {
        return ['data' => Plan::orderBy('sort')->get(), 'modules' => collect(config('modules'))->map(fn ($m, $k) => ['key' => $k, 'label' => $m['label'], 'always' => (bool) ($m['always'] ?? false)])->values(),
            'limits' => Plan::LIMITS, 'in_use' => Tenant::select('plan_id', DB::raw('count(*) as n'))->groupBy('plan_id')->pluck('n', 'plan_id')];
    }

    public function savePlan(Request $request, ?int $id = null)
    {
        $this->allow('plans');
        $d = $request->validate(['key' => [$id ? 'sometimes' : 'required', 'alpha_dash', 'max:40', Rule::unique('central.plans', 'key')->ignore($id)],
            'name' => ['required', 'string', 'max:80'], 'tagline' => ['nullable', 'string', 'max:190'],
            'price_monthly' => ['required', 'numeric', 'min:0'], 'price_annual' => ['required', 'numeric', 'min:0'], 'trial_days' => ['required', 'integer', 'between:0,90'],
            'modules' => ['array'], 'modules.*' => ['string'], 'limits' => ['array'], 'is_public' => ['boolean'], 'is_featured' => ['boolean'], 'sort' => ['integer']]);
        $d['price_monthly'] = (int) round($d['price_monthly'] * 100);
        $d['price_annual'] = (int) round($d['price_annual'] * 100);
        $d['limits'] = collect(Plan::LIMITS)->mapWithKeys(fn ($l, $k) => [$k => isset($d['limits'][$k]) && $d['limits'][$k] !== '' && $d['limits'][$k] !== null ? (int) $d['limits'][$k] : null])->all();
        $d['modules'] = array_values(array_intersect($d['modules'] ?? [], array_merge(['*'], array_keys(config('modules')))));
        $plan = $id ? tap(Plan::findOrFail($id))->update($d) : Plan::create($d);

        return $plan->fresh();
    }

    public function invoices(Request $request)
    {
        return ['data' => Invoice::with('tenant:id,name,slug')->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))->latest('id')->limit(500)->get()
            ->map(fn ($i) => $i->toApi() + ['tenant' => $i->tenant?->only(['id', 'name', 'slug'])])];
    }

    public function leads()
    {
        return ['data' => DB::connection('central')->table('platform_leads')->latest('id')->limit(500)->get()];
    }

    public function leadStatus(Request $request, int $id)
    {
        $s = $request->validate(['status' => ['required', Rule::in(['new', 'contacted', 'won', 'lost'])]])['status'];
        DB::connection('central')->table('platform_leads')->where('id', $id)->update(['status' => $s, 'updated_at' => now()]);

        return ['ok' => true];
    }

    public function users()
    {
        $this->allow('staff');

        return ['data' => PlatformUser::orderBy('name')->get(['id', 'name', 'email', 'role', 'two_factor_confirmed_at', 'last_login_at'])];
    }

    public function addUser(Request $request)
    {
        $this->allow('staff');
        $d = $request->validate(['name' => ['required', 'string', 'max:120'], 'email' => ['required', 'email', Rule::unique('central.platform_users', 'email')], 'role' => ['required', Rule::in(PlatformUser::ROLES)]]);
        $password = Str::password(16, symbols: false);
        PlatformUser::create($d + ['password' => $password]);

        return ['ok' => true, 'temporary_password' => $password];
    }
}
