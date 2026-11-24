<?php

namespace App\Platform\Http\Controllers\Console;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Platform\Backups;
use App\Platform\Billing\Billing;
use App\Platform\Console\TenantsUsage;
use App\Platform\Entitlements;
use App\Platform\Models\Invoice;
use App\Platform\Models\Payment;
use App\Platform\Models\Plan;
use App\Platform\Models\PlatformUser;
use App\Platform\Models\Tenant;
use App\Platform\Provisioner;
use App\Platform\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/** Agencies: everything our team can see and do about one workspace. */
class AgencyController extends Base
{
    // ---- list, create ------------------------------------------------------------------------------

    public function index(Request $request)
    {
        $q = trim((string) $request->query('q'));

        return ['data' => Tenant::with('plan', 'manager:id,name')->when($request->query('status'), fn ($x, $s) => $x->where('status', $s))
            ->when($request->query('plan'), fn ($x, $p) => $x->whereHas('plan', fn ($w) => $w->where('key', $p)))
            ->when($q !== '', fn ($x) => $x->where(fn ($w) => $w->where('name', 'like', "%$q%")->orWhere('slug', 'like', "%$q%")->orWhere('email', 'like', "%$q%")))
            ->latest()->limit(1000)->get()->map(fn ($t) => $this->row($t)),
            'plans' => Plan::orderBy('sort')->get(['key', 'name'])];
    }

    private function row(Tenant $t): array
    {
        return ['id' => $t->id, 'name' => $t->name, 'slug' => $t->slug, 'host' => $t->host(), 'status' => $t->status, 'plan' => $t->plan?->name, 'plan_key' => $t->plan?->key,
            'cycle' => $t->billing_cycle, 'email' => $t->email, 'province' => $t->province, 'created_at' => self::iso($t->created_at), 'trial_ends_at' => self::iso($t->trial_ends_at),
            'next_billing_at' => self::iso($t->next_billing_at), 'storage_mb' => round(($t->usage['storage_bytes'] ?? 0) / 1024 ** 2, 1), 'card' => (bool) $t->payfast_token,
            'mrr' => in_array($t->status, DashboardController::PAYING, true) ? round($t->monthlyCents() / 100, 2) : 0, 'users' => $t->usage['users'] ?? null,
            'last_login_at' => $t->usage['last_login_at'] ?? null, 'health' => self::health($t), 'manager' => $t->manager?->name, 'tags' => $t->tags ?? []];
    }

    /** How likely this agency is to stay: paid up, and used recently. */
    public static function health(Tenant $t): string
    {
        $last = isset($t->usage['last_login_at']) ? (int) \Illuminate\Support\Carbon::parse($t->usage['last_login_at'])->diffInDays(now()) : null;

        return match (true) {
            in_array($t->status, ['cancelled', 'failed', 'provisioning'], true) => 'none',
            in_array($t->status, ['suspended', 'locked'], true) => 'risk',
            $last === null => $t->created_at->gt(now()->subDays(7)) ? 'new' : 'risk',
            $last > 21 => 'risk',
            $last > 7 || $t->status === 'past_due' => 'watch',
            default => 'good',
        };
    }

    /** Create a workspace by hand (e.g. after a sales call). */
    public function store(Request $request, Provisioner $provisioner)
    {
        $this->allow('agencies');
        $me = $this->me();
        $d = $request->validate(['slug' => ['required', 'string', function ($a, $v, $fail) {
            if ($p = Tenant::slugProblem(strtolower((string) $v))) {
                $fail($p);
            }
        }], 'name' => ['required', 'string', 'max:120'], 'email' => ['required', 'email', 'max:190'],
            'admin_name' => ['required', 'string', 'max:120'], 'mobile' => ['nullable', 'string', 'max:30'], 'ppra_number' => ['nullable', 'string', 'max:40'], 'province' => ['nullable', 'string', 'max:40'],
            'plan' => ['required', Rule::exists('central.plans', 'key')], 'billing_cycle' => ['nullable', Rule::in(['monthly', 'annual'])],
            'trial_days' => ['nullable', 'integer', 'between:0,365'], 'custom_price' => ['nullable', 'numeric', 'between:0,1000000'], 'lead_id' => ['nullable', 'integer']]);
        try {
            $t = $provisioner->provision(['email' => strtolower($d['email'])] + $d);
        } catch (Throwable $e) {
            report($e);
            $failed = Tenant::where('slug', strtolower($d['slug']))->first();

            return response()->json(['message' => 'The workspace could not be set up: '.mb_substr($e->getMessage(), 0, 250), 'id' => $failed?->id], 422);
        }
        $t->update(array_filter(['trial_ends_at' => isset($d['trial_days']) ? now()->addDays($d['trial_days']) : null, 'account_manager_id' => $me->id,
            'custom_price_cents' => isset($d['custom_price']) ? (int) round($d['custom_price'] * 100) : null, 'data' => array_filter(($t->data ?? []) + ['mobile' => $d['mobile'] ?? null])], fn ($v) => $v !== null));
        if (! empty($d['lead_id'])) {
            $this->central('platform_leads')->where('id', $d['lead_id'])->update(['status' => 'won', 'tenant_id' => $t->id, 'updated_at' => now()]);
            $this->central('platform_lead_notes')->insert(['lead_id' => $d['lead_id'], 'platform_user_id' => $me->id, 'kind' => 'system', 'body' => 'Became an agency: '.$t->name, 'created_at' => now(), 'updated_at' => now()]);
        }
        self::write($me, 'created', 'Workspace '.$t->host().' created', $t);

        return $this->show($t->id);
    }

    // ---- one agency -------------------------------------------------------------------------------

    public function show(string $id)
    {
        $t = Tenant::with('plan', 'manager:id,name')->findOrFail($id);

        return ['tenant' => collect($t->toArray())->except(['data', 'usage', 'plan', 'manager'])->merge($this->row($t))->merge([
            'url' => $t->url(''), 'card_hint' => $t->card_hint, 'admin_name' => $t->data['admin_name'] ?? null, 'mobile' => $t->data['mobile'] ?? null, 'agents' => $t->data['agents'] ?? null,
            'plan' => $t->plan?->only(['id', 'key', 'name', 'price_monthly', 'price_annual', 'limits']), 'price' => $t->priceCents() / 100, 'monthly' => round($t->monthlyCents() / 100, 2),
            'custom_price' => $t->custom_price_cents !== null ? $t->custom_price_cents / 100 : null, 'credit' => $t->credit_cents / 100, 'manager' => $t->manager?->only(['id', 'name']),
            'addons' => (object) ($t->addons ?? []), 'usage' => (object) ($t->usage ?? []), 'tags' => $t->tags ?? [], 'terms_at' => $t->data['terms_at'] ?? null]),
            'events' => $this->events($t), 'notes' => $this->notes($t),
            'invoices' => Invoice::where('tenant_id', $t->id)->latest('id')->get()->map->toApi(),
            'payments' => Payment::where('tenant_id', $t->id)->latest('id')->limit(50)->get()->map(fn ($p) => $p->only(['id', 'reference', 'method', 'status', 'message', 'invoice_id']) + ['amount' => $p->amount_cents / 100, 'created_at' => self::iso($p->created_at)]),
            'plans' => Plan::orderBy('sort')->get()->map(fn ($p) => $p->only(['key', 'name', 'limits']) + ['price_monthly' => $p->price_monthly / 100, 'price_annual' => $p->price_annual / 100]),
            'addon_prices' => Billing::ADDON_PRICES, 'limits' => Plan::LIMITS, 'managers' => PlatformUser::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'dunning' => ['suspend' => (int) config('platform.billing.suspend_after_days'), 'lock' => (int) config('platform.billing.lock_after_days'), 'cancel' => (int) config('platform.billing.cancel_after_days')]];
    }

    private function events(Tenant $t)
    {
        return $t->events()->latest('id')->limit(200)->get()->map(fn ($e) => ['type' => $e->type, 'message' => $e->message, 'at' => self::iso($e->created_at)]);
    }

    private function notes(Tenant $t)
    {
        $names = $this->names();

        return $this->central('tenant_notes')->where('tenant_id', $t->id)->orderByDesc('pinned')->latest('id')->get()
            ->map(fn ($n) => ['id' => $n->id, 'body' => $n->body, 'pinned' => (bool) $n->pinned, 'by' => $names[$n->platform_user_id] ?? '—', 'at' => self::iso($n->created_at)]);
    }

    /** Live from the agency's own database: what they use against their limits, brand, and how far they got. */
    public function live(string $id, Tenancy $tenancy, Entitlements $ent)
    {
        $t = Tenant::with('plan')->findOrFail($id);
        abort_unless($t->provisioned_at, 422, 'This workspace is not set up yet.');
        $out = $tenancy->run($t, function () use ($ent) {
            $b = Setting::current()->branding();

            return ['limits' => collect(Plan::LIMITS)->map(fn ($label, $k) => ['key' => $k, 'label' => $label, 'limit' => $ent->limit($k), 'used' => $ent->usage($k)])->values(),
                'brand' => ['company' => $b['company_name'], 'primary' => $b['brand']['primary'] ?? null, 'has_logo' => $b['has_logo']], 'activity' => TenantsUsage::activity(),
                'modules' => collect(config('modules'))->map(fn ($m, $k) => ['key' => $k, 'label' => $m['label'], 'on' => $ent->allows($k)])->values()];
        });
        $t->update(['usage' => array_merge($t->usage ?? [], $out['activity'])]);
        $out['brand']['logo_url'] = $t->url('branding/logo');

        return $out;
    }

    public function update(Request $request, string $id)
    {
        $this->allow('agencies');
        $t = Tenant::findOrFail($id);
        $d = $request->validate(['name' => ['sometimes', 'required', 'string', 'max:120'], 'email' => ['sometimes', 'required', 'email', 'max:190'], 'admin_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'mobile' => ['sometimes', 'nullable', 'string', 'max:30'], 'ppra_number' => ['sometimes', 'nullable', 'string', 'max:40'], 'province' => ['sometimes', 'nullable', 'string', 'max:40'],
            'vat_number' => ['sometimes', 'nullable', 'string', 'max:30'], 'billing_address' => ['sometimes', 'nullable', 'string', 'max:250'],
            'account_manager_id' => ['sometimes', 'nullable', Rule::exists('central.platform_users', 'id')], 'tags' => ['sometimes', 'array', 'max:10'], 'tags.*' => ['string', 'max:30']]);
        $data = $t->data ?? [];
        foreach (['admin_name', 'mobile'] as $k) {
            if (array_key_exists($k, $d)) {
                $data[$k] = $d[$k];
            }
        }
        $t->update(collect($d)->except(['admin_name', 'mobile'])->all() + ['data' => $data]);
        $this->audit('details', 'Details changed: '.implode(', ', array_map(fn ($k) => str_replace('_', ' ', preg_replace('/_id$/', '', $k)), array_keys($d))), $t);

        return $this->show($id);
    }

    // ---- actions ----------------------------------------------------------------------------------

    /** Support and billing actions; every one is on the agency's timeline and in the audit trail. */
    public function action(Request $request, string $id, Billing $billing, Provisioner $provisioner)
    {
        $t = Tenant::with('plan')->findOrFail($id);
        $d = $request->validate(['action' => ['required', Rule::in(['suspend', 'unsuspend', 'reactivate', 'extend_trial', 'set_plan', 'set_addons', 'cancel', 'cancel_at_end', 'undo_cancel',
            'void_invoice', 'mark_paid', 'send_invoice', 'charge_card', 'create_invoice', 'credit', 'forget_card', 'retry_setup'])],
            'days' => ['nullable', 'integer', 'between:1,365'], 'plan' => ['required_if:action,set_plan', 'nullable', Rule::exists('central.plans', 'key')], 'cycle' => ['nullable', Rule::in(['monthly', 'annual'])],
            'prorata' => ['nullable', 'boolean'], 'custom_price' => ['nullable', 'numeric', 'between:0,1000000'], 'invoice_id' => ['nullable', 'integer'], 'reason' => ['nullable', 'string', 'max:200'],
            'addons' => ['nullable', 'array'], 'addons.*' => ['integer', 'between:0,10000'], 'amount' => ['required_if:action,credit', 'nullable', 'numeric', 'between:-1000000,1000000'],
            'method' => ['nullable', Rule::in(['eft', 'card', 'cash', 'other'])], 'reference' => ['nullable', 'string', 'max:60'], 'paid_on' => ['nullable', 'date', 'before_or_equal:today'],
            'description' => ['required_if:action,create_invoice', 'nullable', 'string', 'max:190'], 'lines' => ['required_if:action,create_invoice', 'array', 'max:20'],
            'lines.*.label' => ['required', 'string', 'max:190'], 'lines.*.amount' => ['required', 'numeric', 'between:-1000000,1000000'], 'send' => ['nullable', 'boolean']],
            ['lines.required_if' => 'Add at least one line.', 'description.required_if' => 'Say what the invoice is for.', 'amount.required_if' => 'Enter an amount.']);
        $a = $d['action'];
        $this->allow(in_array($a, ['void_invoice', 'mark_paid', 'send_invoice', 'charge_card', 'create_invoice', 'credit', 'set_plan', 'set_addons', 'forget_card'], true) ? 'billing' : 'support');
        $inv = in_array($a, ['void_invoice', 'mark_paid', 'send_invoice', 'charge_card'], true) ? Invoice::where('tenant_id', $t->id)->findOrFail($d['invoice_id'] ?? 0) : null;
        abort_if($inv && $inv->status !== 'open', 422, 'That invoice is already '.$inv?->status.'.');
        $rand = fn (int $c) => 'R '.number_format($c / 100, 2, '.', ' ');
        $label = '';
        switch ($a) {
            case 'suspend':
                $t->update(['status' => 'suspended']);
                $label = 'Made read-only';
                break;
            case 'unsuspend':
            case 'reactivate':
                $open = $billing->openInvoice($t);
                $t->update(['status' => $open ? 'past_due' : ($t->trial_ends_at?->isFuture() && ! $t->current_period_end ? 'trialing' : 'active'), 'past_due_since' => $open ? now() : null, 'cancel_at_period_end' => null]);
                $label = 'Opened again';
                break;
            case 'extend_trial':
                $days = $d['days'] ?? 7;
                $t->update(['status' => 'trialing', 'trial_ends_at' => ($t->trial_ends_at && $t->trial_ends_at->isFuture() ? $t->trial_ends_at : now())->addDays($days), 'past_due_since' => null]);
                Invoice::where('tenant_id', $t->id)->where('status', 'open')->update(['status' => 'void']);
                $label = 'Trial extended by '.$days.' days to '.$t->trial_ends_at->format('j M Y');
                break;
            case 'set_plan':
                $plan = Plan::where('key', $d['plan'])->firstOrFail();
                $cycle = $d['cycle'] ?? $t->billing_cycle;
                $custom = isset($d['custom_price']) ? (int) round($d['custom_price'] * 100) : null;
                if ($request->boolean('prorata')) {
                    $billing->changePlan($t, $plan, $cycle, $custom);
                } else {
                    $t->update(['plan_id' => $plan->id, 'billing_cycle' => $cycle, 'custom_price_cents' => $custom]);
                }
                $label = 'Package: '.$plan->name.' ('.$cycle.')'.($custom !== null ? ' at '.$rand($custom) : '').($request->boolean('prorata') ? ', charged pro rata' : ', from the next invoice');
                break;
            case 'set_addons':
                $addons = array_filter(array_map('intval', array_intersect_key($d['addons'] ?? [], Billing::ADDON_PRICES)));
                $t->update(['addons' => $addons]);
                $label = 'Add-ons: '.($addons ? collect($addons)->map(fn ($n, $k) => $n.' '.strtolower(Plan::LIMITS[$k]))->implode(', ') : 'none');
                break;
            case 'cancel':
                $t->update(['status' => 'cancelled', 'cancel_at_period_end' => null]);
                $label = 'Cancelled';
                break;
            case 'cancel_at_end':
                $t->update(['cancel_at_period_end' => now()]);
                $label = 'Will end with the paid period'.($t->current_period_end ? ' on '.$t->current_period_end->format('j M Y') : '');
                break;
            case 'undo_cancel':
                $t->update(['cancel_at_period_end' => null]);
                $label = 'Cancellation withdrawn';
                break;
            case 'void_invoice':
                $inv->update(['status' => 'void']);
                if (! $billing->openInvoice($t) && in_array($t->status, ['past_due', 'suspended', 'locked'], true)) {
                    $t->update(['status' => 'active', 'past_due_since' => null]);
                }
                $label = 'Invoice '.$inv->number.' voided';
                break;
            case 'mark_paid':
                Payment::create(['tenant_id' => $t->id, 'invoice_id' => $inv->id, 'reference' => 'M'.strtoupper(Str::random(12)), 'method' => $d['method'] ?? 'eft', 'amount_cents' => $inv->total_cents,
                    'status' => 'complete', 'message' => trim(($d['reference'] ?? '').' · recorded by '.$this->me()->name, ' ·')]);
                $billing->paid($inv, $t);
                if (! empty($d['paid_on'])) {
                    $inv->update(['paid_at' => \Illuminate\Support\Carbon::parse($d['paid_on'])->setTimeFrom(now())]);
                }
                $label = 'Invoice '.$inv->number.' marked paid ('.($d['method'] ?? 'eft').($d['reference'] ?? '' ? ', '.$d['reference'] : '').')';
                break;
            case 'send_invoice':
                app(\App\Platform\Billing\Notices::class)->paymentDue($t, $inv, $billing->payLink($inv));
                $label = 'Invoice '.$inv->number.' emailed to '.$t->email;
                break;
            case 'charge_card':
                abort_unless($t->payfast_token, 422, 'This agency has no saved card.');
                $p = $billing->chargeCard($t, $inv);
                abort_if($p->status === 'failed', 422, 'The card was not charged: '.$p->message);
                $label = 'Card charged for '.$inv->number;
                break;
            case 'create_invoice':
                $lines = array_map(fn ($l) => ['label' => $l['label'], 'cents' => (int) round($l['amount'] * 100)], $d['lines']);
                abort_if(array_sum(array_column($lines, 'cents')) <= 0, 422, 'The total must be more than R0. To give money back, add a credit instead.');
                $new = $billing->createInvoice($t, $t->plan, $lines, null, null, $d['description']);
                if ($request->boolean('send') && $new->status === 'open') {
                    app(\App\Platform\Billing\Notices::class)->paymentDue($t, $new, $billing->payLink($new));
                }
                $label = 'Invoice '.$new->number.' created: '.$rand($new->total_cents);
                break;
            case 'credit':
                $cents = (int) round($d['amount'] * 100);
                abort_if($t->credit_cents + $cents < 0, 422, 'They only have '.$rand($t->credit_cents).' in credit.');
                $t->update(['credit_cents' => $t->credit_cents + $cents]);
                $label = 'Credit of '.$rand(abs($cents)).($cents < 0 ? ' taken back' : ' given');
                break;
            case 'forget_card':
                $t->update(['payfast_token' => null, 'card_hint' => null]);
                $label = 'Saved card removed';
                break;
            case 'retry_setup':
                $me = $this->me();
                try {
                    $provisioner->resume($t);
                } catch (Throwable $e) {
                    return response()->json(['message' => 'Set-up failed again: '.mb_substr($e->getMessage(), 0, 250)], 422);
                }
                self::write($me, 'retry_setup', 'Set-up finished', $t);

                return $this->show($t->id) + ['message' => 'Workspace ready'];
        }
        $this->audit($a, $label.(! empty($d['reason']) ? ': '.$d['reason'] : ''), $t, array_filter(['days' => $d['days'] ?? null, 'plan' => $d['plan'] ?? null]));

        return $this->show($t->id) + ['message' => $label];
    }

    /** One-time, 60-second link that signs a support person into the agency as its first admin (logged on both sides). */
    public function impersonate(Request $request, string $id)
    {
        $this->allow('support');
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:200']])['reason'];
        $t = Tenant::whereIn('status', Tenant::OPEN)->findOrFail($id);
        $token = Str::random(48);
        $this->central('impersonations')->insert(['token_hash' => hash('sha256', $token), 'tenant_id' => $t->id,
            'platform_user_id' => $this->me()->id, 'reason' => $reason, 'expires_at' => now()->addSeconds(60), 'created_at' => now(), 'updated_at' => now()]);
        $this->audit('impersonate', 'Support sign-in: '.$reason, $t);

        return ['url' => $t->url('platform-sso?token='.$token)];
    }

    // ---- notes ------------------------------------------------------------------------------------

    public function addNote(Request $request, string $id)
    {
        $t = Tenant::findOrFail($id);
        $body = $request->validate(['body' => ['required', 'string', 'max:4000']])['body'];
        $this->central('tenant_notes')->insert(['tenant_id' => $t->id, 'platform_user_id' => $this->me()->id, 'body' => $body, 'created_at' => now(), 'updated_at' => now()]);

        return ['notes' => $this->notes($t)];
    }

    public function updateNote(Request $request, string $id, int $note)
    {
        $t = Tenant::findOrFail($id);
        $row = $this->central('tenant_notes')->where('tenant_id', $t->id)->where('id', $note);
        abort_unless($row->exists(), 404);
        $request->isMethod('delete') ? $row->delete() : $row->update(['pinned' => $request->boolean('pinned'), 'updated_at' => now()]);

        return ['notes' => $this->notes($t)];
    }

    // ---- the agency's people ----------------------------------------------------------------------

    public function people(string $id, Tenancy $tenancy)
    {
        $t = Tenant::findOrFail($id);
        abort_unless($t->provisioned_at, 422, 'This workspace is not set up yet.');

        return ['data' => $tenancy->run($t, fn () => User::with('roles', 'branch:id,name')->orderBy('name')->limit(1000)->get()->map(fn ($u) => [
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'phone' => $u->phone, 'role' => $u->roles->pluck('name')->map(fn ($r) => str_replace('_', ' ', $r))->implode(', '), 'branch' => $u->branch?->name,
            'status' => $u->status, 'two_factor' => (bool) $u->two_factor_confirmed_at, 'locked' => (bool) $u->locked_until?->isFuture(), 'last_login_at' => self::iso($u->last_login_at)])->all())];
    }

    /** Help one of their people sign in: new password link, unlock, two-factor reset, suspend or restore. */
    public function personAction(Request $request, string $id, int $user, Tenancy $tenancy)
    {
        $this->allow('support');
        $t = Tenant::findOrFail($id);
        $do = $request->validate(['do' => ['required', Rule::in(['password_link', 'unlock', 'reset_two_factor', 'suspend', 'restore'])]])['do'];
        $me = $this->me();
        [$email, $message] = $tenancy->run($t, function () use ($user, $do, $me, $t) {
            $u = User::findOrFail($user);
            $message = match ($do) {
                'password_link' => 'Password link sent to '.$u->email, 'unlock' => $u->name.' can try to sign in again', 'reset_two_factor' => 'Two-factor was reset for '.$u->name,
                'suspend' => $u->name.' can no longer sign in', 'restore' => $u->name.' can sign in again',
            };
            match ($do) {
                'unlock' => $u->forceFill(['failed_logins' => 0, 'locked_until' => null])->save(),
                'reset_two_factor' => $u->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null])->save(),
                'suspend' => $u->update(['status' => 'suspended']),
                'restore' => $u->update(['status' => 'active']),
                'password_link' => $this->passwordLink($u, $t),
            };
            AuditLog::write('support', config('platform.product_name').' support ('.$me->email.'): '.$message, $u);

            return [$u->email, $message];
        });
        self::write($me, 'person.'.$do, $message, $t, ['user' => $email]);

        return ['message' => $message] + $this->people($id, $tenancy);
    }

    private function passwordLink(User $u, Tenant $t): void
    {
        // The link must open the agency's own address, not the console's.
        $root = rtrim($t->url(''), '/');
        \Illuminate\Support\Facades\URL::forceRootUrl($root);
        \Illuminate\Support\Facades\URL::forceScheme((string) parse_url($root, PHP_URL_SCHEME));
        try {
            Password::broker()->sendResetLink(['email' => $u->email]);
        } finally {
            \Illuminate\Support\Facades\URL::forceRootUrl(null);
            \Illuminate\Support\Facades\URL::forceScheme(null);
        }
    }

    // ---- backups ----------------------------------------------------------------------------------

    public function backups(string $id, Backups $backups)
    {
        $t = Tenant::findOrFail($id);

        return ['data' => collect(Storage::disk('backups')->files($backups->folder($t)))->filter(fn ($f) => str_ends_with($f, '.sql.gz'))->sortDesc()->take(60)->values()
            ->map(fn ($f) => ['file' => basename($f), 'size' => rescue(fn () => Storage::disk('backups')->size($f), null, false),
                'at' => rescue(fn () => \Illuminate\Support\Carbon::createFromFormat('Y-m-d-His', basename($f, '.sql.gz'))->toIso8601String(), null, false)])];
    }

    public function backupNow(string $id, Backups $backups)
    {
        $this->allow('support');
        $t = Tenant::findOrFail($id);
        abort_unless($t->provisioned_at, 422, 'This workspace is not set up yet.');
        $me = $this->me();
        @set_time_limit(600);
        $backups->backup($t);
        self::write($me, 'backup', 'Backup made from the console', $t);

        return $this->backups($id, $backups) + ['message' => 'Backup made'];
    }

    /** The whole of an agency's data: owners only, and always written down. */
    public function backupDownload(string $id, string $file, Backups $backups)
    {
        $this->allow('system');
        $t = Tenant::findOrFail($id);
        abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}-\d{6}\.sql\.gz$/', $file), 404);
        $path = $backups->folder($t).'/'.$file;
        abort_unless(Storage::disk('backups')->exists($path), 404);
        $this->audit('backup.download', 'Backup '.$file.' downloaded', $t);

        return Storage::disk('backups')->download($path, $t->slug.'-'.$file);
    }
}
