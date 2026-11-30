<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\ClientProfile;
use App\Models\ClientType;
use App\Models\User;
use App\Services\Mailer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * Client accounts: register (choosing what kind of client you are), confirm your email with a 6-digit code, then
 * you are signed in. Signing in, signing out and password resets use the CRM's own sign-in.
 */
class ClientAuthController extends Controller
{
    /** POST client/register */
    public function register(Request $request)
    {
        abort_unless($request->hasSession(), 400, 'Register from the client portal.');
        $types = ClientType::where('active', true)->pluck('is_business', 'key');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:160'],
            'phone' => ['required', 'string', 'max:30', 'regex:/^[+0-9 ()-]{9,}$/'],
            'password' => ['required', 'string', Password::min(8)->letters()->numbers()],
            'client_type' => ['required', Rule::in($types->keys()->all())],
            'organisation' => [($types[$request->input('client_type')] ?? false) ? 'required' : 'nullable', 'string', 'max:160'],
            'registration_number' => ['nullable', 'string', 'max:60'],
            'ppra_number' => ['nullable', 'string', 'max:40'],
            'popia' => ['accepted'],
            'marketing' => ['sometimes', 'boolean'],
        ], [
            'client_type.required' => 'Choose what kind of client you are.', 'popia.accepted' => 'Please accept how we use your personal information (POPIA).',
            'organisation.required' => 'Enter the registered name of your company, trust, agency or firm.', 'phone.regex' => 'Enter a valid cell number.',
        ]);
        $existing = User::where('email', $data['email'])->first();
        if ($existing) {
            // Not yet confirmed and it is the same person starting again: send a fresh code rather than an error.
            if ($existing->isPortalClient() && ! $existing->email_verified_at && Auth::guard('web')->validate(['email' => $data['email'], 'password' => $data['password']])) {
                $this->sendCode($existing);

                return ['verify_email' => true, 'email' => $existing->email];
            }
            throw ValidationException::withMessages(['email' => 'There is already an account with this email. Sign in instead, or reset your password.']);
        }
        $user = DB::transaction(function () use ($data) {
            $user = User::create(['name' => $data['name'], 'email' => strtolower($data['email']), 'phone' => $data['phone'], 'password' => $data['password'], 'status' => 'active']);
            $user->assignRole('client');
            ClientProfile::create(['user_id' => $user->id, 'client_type' => $data['client_type'], 'phone' => $data['phone'], 'organisation' => $data['organisation'] ?? null,
                'registration_number' => $data['registration_number'] ?? null, 'ppra_number' => $data['ppra_number'] ?? null,
                'marketing_consent' => (bool) ($data['marketing'] ?? false), 'popia_consent_at' => now()]);

            return $user;
        });
        $this->sendCode($user);

        return ['verify_email' => true, 'email' => $user->email];
    }

    /** Emails a 6-digit code (valid 30 minutes). */
    public function sendCode(User $user): void
    {
        $key = 'client-verify:'.$user->id;
        $sent = Cache::get($key);
        if ($sent && now()->timestamp - $sent['at'] < 30) {
            return; // one email per 30 seconds is plenty
        }
        $code = (string) random_int(100000, 999999);
        Cache::put($key, ['hash' => hash('sha256', $code), 'at' => now()->timestamp, 'tries' => 0], now()->addMinutes(30));
        app(Mailer::class)->send($user->email, 'Your confirmation code: '.$code,
            "Welcome to the ".\App\Models\Setting::current()->company_name." client portal.\n\nYour confirmation code is {$code}. It is valid for 30 minutes.\n\nIf you did not register, you can ignore this email.",
            $user, null, null, ['heading' => 'Confirm your email']);
    }

    /** POST client/verify {email, code} — confirms the email and signs the client in. */
    public function verify(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email'], 'code' => ['required', 'string', 'size:6']]);
        $user = User::where('email', strtolower($data['email']))->first();
        $key = 'client-verify:'.($user?->id ?? 0);
        $c = Cache::get($key);
        if (! $user || ! $user->isPortalClient() || ! $c || $c['tries'] >= 5 || ! hash_equals($c['hash'], hash('sha256', $data['code']))) {
            if ($c) {
                Cache::put($key, ['tries' => $c['tries'] + 1] + $c, now()->addMinutes(30));
            }
            throw ValidationException::withMessages(['code' => $c && $c['tries'] >= 5 ? 'Too many tries. Ask for a new code.' : 'That code is not right, or it has expired.']);
        }
        Cache::forget($key);
        $user->forceFill(['email_verified_at' => now(), 'last_login_at' => now()])->save();
        Auth::guard('web')->login($user, true);
        $request->session()->regenerate();

        return ClientController::me($user);
    }

    /** POST client/resend {email} */
    public function resend(Request $request)
    {
        $email = strtolower($request->validate(['email' => ['required', 'email']])['email']);
        $user = User::where('email', $email)->first();
        if ($user && $user->isPortalClient() && ! $user->email_verified_at) {
            $this->sendCode($user);
        }

        return ['sent' => true]; // same answer either way, so nobody can probe for accounts
    }
}
