<?php

namespace App\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Platform\Billing\Billing;
use App\Platform\Mail\PlatformMessage;
use App\Platform\Models\Plan;
use App\Platform\Models\Tenant;
use App\Platform\Provisioner;
use App\Platform\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Throwable;

/**
 * The marketing website's API (central domain): plans, workspace address check, sign-up with live progress,
 * find-my-workspace, contact and demo requests. See deploy/site-contract.md for the matching data-* attributes.
 */
class PublicController extends Controller
{
    public const PROVINCES = ['Eastern Cape', 'Free State', 'Gauteng', 'KwaZulu-Natal', 'Limpopo', 'Mpumalanga', 'North West', 'Northern Cape', 'Western Cape'];

    public const STEPS = ['database' => 'Creating your workspace', 'tables' => 'Setting up your books', 'reference' => 'Adding roles, pipeline and accounts',
        'brand' => 'Adding your brand', 'admin' => 'Creating your sign-in', 'ready' => 'Ready'];

    public function plans()
    {
        return ['plans' => Plan::where('is_public', true)->orderBy('sort')->get()->map->toPublic(), 'currency' => 'ZAR', 'vat_included' => true,
            'addons' => Billing::ADDON_PRICES, 'trial_days' => (int) config('platform.trial_days'),
            'signups_open' => (bool) config('platform.signups_open', true), 'support' => \Illuminate\Support\Arr::only(config('platform.support'), ['email', 'phone', 'whatsapp']),
            'modules' => collect(config('modules'))->map(fn ($m, $k) => ['key' => $k, 'label' => $m['label'], 'about' => $m['about'] ?? ''])->values()];
    }

    public function slug(Request $request)
    {
        $slug = strtolower(trim((string) $request->query('slug')));
        $problem = Tenant::slugProblem($slug);

        return ['slug' => $slug, 'available' => $problem === null, 'reason' => $problem, 'preview' => $slug.'.'.config('platform.central_domain')];
    }

    /** POST /api/public/signup — validates, records the agency, and sets it up right after answering. */
    public function signup(Request $request, Provisioner $provisioner)
    {
        if ($request->filled('website')) { // honeypot: bots fill every field
            return response()->json(['message' => 'Thanks!'], 202);
        }
        abort_unless(config('platform.signups_open', true), 422, 'We are not taking new sign-ups right now. Book a demo and we’ll be in touch.');
        $d = $request->validate([
            'plan' => ['required', Rule::exists('central.plans', 'key')->where('is_public', true)],
            'billing_cycle' => ['required', Rule::in(['monthly', 'annual'])],
            'company_name' => ['required', 'string', 'max:120'],
            'slug' => ['required', 'string', function ($attr, $v, $fail) {
                if ($p = Tenant::slugProblem(strtolower((string) $v))) {
                    $fail($p);
                }
            }],
            'ppra_number' => ['nullable', 'string', 'max:40'],
            'province' => ['nullable', Rule::in(self::PROVINCES)],
            'agents' => ['nullable', 'integer', 'between:1,5000'],
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190'],
            'mobile' => ['nullable', 'string', 'max:30'],
            'password' => ['required', Password::min(10)->letters()->numbers()],
            'terms' => ['accepted'],
            'popia' => ['accepted'],
        ], ['terms.accepted' => 'Please accept the terms of service.', 'popia.accepted' => 'Please agree to how we handle your information (POPIA).']);

        $plan = Plan::where('key', $d['plan'])->first();
        $tenant = Tenant::create([
            'slug' => strtolower($d['slug']), 'name' => $d['company_name'], 'status' => 'provisioning', 'database' => Tenant::databaseFor(strtolower($d['slug'])),
            'email' => strtolower($d['email']), 'ppra_number' => $d['ppra_number'] ?? null, 'province' => $d['province'] ?? null,
            'plan_id' => $plan->id, 'billing_cycle' => $d['billing_cycle'], 'trial_ends_at' => now()->addDays($plan->trial_days ?: config('platform.trial_days')),
            'data' => ['admin_name' => $d['name'], 'mobile' => $d['mobile'] ?? null, 'agents' => $d['agents'] ?? null,
                'password_hash' => Hash::make($d['password']), 'signup_ip' => $request->ip(), 'terms_at' => now()->toIso8601String()],
        ]);
        $tenant->log('signup', 'Signed up for '.$plan->name.' ('.$d['billing_cycle'].')');

        // Set up after answering (the page polls the status). Not a queued closure: that would copy the services
        // instead of using the app's own Tenancy.
        $id = $tenant->id;
        app()->terminating(function () use ($id) {
            // ~100 migrations: allow more than PHP's usual 30 seconds, and finish even if the visitor leaves.
            @set_time_limit(600);
            @ignore_user_abort(true);
            try {
                $t = Tenant::find($id);
                if ($t?->status === 'provisioning') { // once only
                    app(Provisioner::class)->resume($t);
                }
            } catch (Throwable $e) {
                report($e);
            }
        });

        return response()->json(['id' => $tenant->id, 'status_url' => url('/api/public/signup/'.$tenant->id), 'workspace' => $tenant->host()], 201);
    }

    /** GET /api/public/signup/{id} — progress for the "Setting up your workspace" screen. */
    public function status(string $id)
    {
        $t = Tenant::findOrFail($id);
        $done = $t->events()->where('type', 'like', 'step.%')->pluck('type')->map(fn ($x) => substr($x, 5))->all();
        $ready = in_array($t->status, Tenant::OPEN, true);

        return ['status' => $ready ? 'ready' : ($t->status === 'failed' ? 'failed' : 'working'),
            'steps' => collect(self::STEPS)->map(fn ($label, $k) => ['key' => $k, 'label' => $label, 'done' => $k === 'ready' ? $ready : in_array($k, $done, true)])->values(),
            'url' => $ready ? $t->url('auth/Login.html?email='.rawurlencode((string) $t->email)) : null,
            'message' => $t->status === 'failed' ? 'Something went wrong while setting up. We have been notified and will finish it for you shortly.' : null];
    }

    /** POST /api/public/find-workspace — emails the workspaces for an address (never shows them: no account fishing). */
    public function findWorkspace(Request $request)
    {
        $email = strtolower(trim($request->validate(['email' => ['required', 'email']])['email']));
        $ids = DB::connection('central')->table('workspace_users')->where('email_hash', hash('sha256', $email))->pluck('tenant_id');
        $tenants = Tenant::whereIn('id', $ids)->whereIn('status', Tenant::OPEN)->orderBy('name')->get();
        if ($tenants->isNotEmpty()) {
            Mail::to($email)->send(new PlatformMessage('Your '.config('platform.product_name').' workspaces', 'Here are your workspaces',
                $tenants->map(fn ($t) => $t->name.': '.$t->url('auth/Login.html'))->all(), $tenants->first()->url('auth/Login.html?email='.rawurlencode($email)), 'Sign in to '.$tenants->first()->name));
        }

        return ['message' => 'If that address belongs to a workspace, we have emailed you the link. Check your inbox (and spam).'];
    }

    /** GET /api/public/workspace/{slug} — name, logo and colours (mobile app and "enter your workspace address"). */
    public function workspace(string $slug, Tenancy $tenancy)
    {
        $t = Tenant::where('slug', strtolower($slug))->whereIn('status', Tenant::OPEN)->first();
        abort_unless($t, 404, 'No workspace at that address.');
        $b = $tenancy->run($t, fn () => Setting::current()->branding());

        return ['slug' => $t->slug, 'name' => $t->name, 'url' => $t->url(''), 'api' => $t->url('api/v1'), 'logo_url' => $t->url('branding/logo'),
            'icon_url' => $t->url('branding/icon'), 'brand' => $b['brand'], 'system_name' => $b['system_name']];
    }

    /** POST /api/public/contact | demo | newsletter */
    public function lead(Request $request, string $kind)
    {
        abort_unless(in_array($kind, ['contact', 'demo', 'newsletter'], true), 404);
        if ($request->filled('website')) {
            return ['message' => 'Thanks!'];
        }
        $d = $request->validate(['name' => [$kind === 'newsletter' ? 'nullable' : 'required', 'string', 'max:120'], 'email' => ['required', 'email', 'max:190'],
            'phone' => ['nullable', 'string', 'max:40'], 'mobile' => ['nullable', 'string', 'max:40'], 'company' => ['nullable', 'string', 'max:160'],
            'company_name' => ['nullable', 'string', 'max:160'], 'message' => ['nullable', 'string', 'max:4000'],
            'date' => ['nullable', 'date'], 'time' => ['nullable', 'string', 'max:20'], 'agents' => ['nullable', 'integer'], 'popia' => ['nullable']]);
        DB::connection('central')->table('platform_leads')->insert(['kind' => $kind, 'name' => $d['name'] ?? null, 'email' => strtolower($d['email']),
            'phone' => $d['phone'] ?? $d['mobile'] ?? null, 'company' => $d['company'] ?? $d['company_name'] ?? null, 'message' => $d['message'] ?? null,
            'data' => json_encode(array_filter(['date' => $d['date'] ?? null, 'time' => $d['time'] ?? null, 'agents' => $d['agents'] ?? null, 'ip' => $request->ip()])),
            'status' => 'new', 'created_at' => now(), 'updated_at' => now()]);
        try {
            Mail::to(config('platform.billing.email'))->send(new PlatformMessage('New '.$kind.' request — '.($d['company'] ?? $d['company_name'] ?? $d['email']),
                'New '.$kind.' request', array_values(array_filter([($d['name'] ?? '').' <'.$d['email'].'>', $d['phone'] ?? $d['mobile'] ?? null,
                    $d['company'] ?? $d['company_name'] ?? null, isset($d['date']) ? 'Preferred: '.$d['date'].' '.($d['time'] ?? '') : null, $d['message'] ?? null]))));
        } catch (Throwable $e) {
            report($e);
        }

        return ['message' => match ($kind) { 'demo' => 'Thanks — we’ll confirm your demo time by email.', 'newsletter' => 'You’re subscribed.', default => 'Thanks — we’ll be in touch shortly.' }];
    }
}
