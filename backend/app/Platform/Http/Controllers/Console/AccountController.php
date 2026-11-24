<?php

namespace App\Platform\Http\Controllers\Console;

use App\Platform\Models\PlatformUser;
use App\Services\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/** Signing in to the console, your own account, and the console team. */
class AccountController extends Base
{
    // ---- sign in (password + authenticator code; first time: set up the authenticator) -------------

    public function login(Request $request)
    {
        $d = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string'], 'code' => ['nullable', 'string']]);
        $u = PlatformUser::where('email', strtolower($d['email']))->first();
        if (! $u || ! Hash::check($d['password'], $u->password) || ! $u->is_active) {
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
                    'message' => $code === '' ? '' : 'That code is not right. Wait for the next one and try again.'], $code === '' ? 200 : 422);
            }
            $u->update(['two_factor_confirmed_at' => now()]);
        } elseif ($code === '' || ! Totp::verify($u->two_factor_secret, $code)) {
            if ($code !== '') {
                self::write($u, 'login.failed', 'Wrong two-factor code for '.$u->email);
            }

            return response()->json(['needs_code' => true, 'message' => $code === '' ? '' : 'That code is not right. Wait for the next one and try again.'], $code === '' ? 200 : 422);
        }
        Auth::guard('platform')->login($u);
        $request->session()->regenerate();
        $u->update(['last_login_at' => now(), 'last_login_ip' => $request->ip()]);
        self::write($u, 'login', $u->name.' signed in');

        return ['ok' => true] + $this->whoami();
    }

    public function logout(Request $request)
    {
        Auth::guard('platform')->logout();
        $request->session()->invalidate();

        return ['ok' => true];
    }

    public function whoami()
    {
        $u = $this->me();

        return ['user' => $u->only(['id', 'name', 'email', 'role']) + ['last_login_at' => self::iso($u->last_login_at), 'can' => PlatformUser::ABILITIES[$u->role] ?? []],
            'product' => config('platform.product_name'), 'domain' => config('platform.central_domain'), 'version' => config('morena.version')];
    }

    // ---- your own account ---------------------------------------------------------------------------

    public function updateMe(Request $request)
    {
        $u = $this->me();
        $d = $request->validate(['name' => ['required', 'string', 'max:120'], 'email' => ['required', 'email', Rule::unique('central.platform_users', 'email')->ignore($u->id)]]);
        $u->update(['name' => $d['name'], 'email' => strtolower($d['email'])]);
        $this->audit('account', 'Updated their own details');

        return $this->whoami();
    }

    public function password(Request $request)
    {
        $d = $request->validate(['current_password' => ['required', 'string'], 'password' => ['required', 'confirmed', Password::min(12)->letters()->numbers()]]);
        if (! Hash::check($d['current_password'], $this->me()->password)) {
            return response()->json(['message' => 'Please check the highlighted fields.', 'errors' => ['current_password' => ['That is not your current password.']]], 422);
        }
        $this->me()->update(['password' => $d['password']]);
        $request->session()->regenerate();
        $this->audit('account.password', 'Changed their own password');

        return ['ok' => true];
    }

    /** Move to a new phone: the next sign-in sets up the authenticator again. */
    public function resetMyTwoFactor(Request $request)
    {
        $d = $request->validate(['current_password' => ['required', 'string']]);
        if (! Hash::check($d['current_password'], $this->me()->password)) {
            return response()->json(['message' => 'Please check the highlighted fields.', 'errors' => ['current_password' => ['That is not your current password.']]], 422);
        }
        $this->me()->update(['two_factor_secret' => null, 'two_factor_confirmed_at' => null]);
        $this->audit('account.2fa', 'Reset their own two-factor sign-in');

        return $this->logout($request);
    }

    // ---- console team -----------------------------------------------------------------------------

    public function users()
    {
        return ['data' => PlatformUser::orderBy('name')->get()->map(fn ($u) => $u->only(['id', 'name', 'email', 'role', 'is_active', 'last_login_ip'])
            + ['two_factor' => (bool) $u->two_factor_confirmed_at, 'last_login_at' => self::iso($u->last_login_at), 'created_at' => self::iso($u->created_at)]),
            'abilities' => PlatformUser::ABILITIES];
    }

    public function addUser(Request $request)
    {
        $this->allow('staff');
        $d = $request->validate(['name' => ['required', 'string', 'max:120'], 'email' => ['required', 'email', Rule::unique('central.platform_users', 'email')], 'role' => ['required', Rule::in(PlatformUser::ROLES)]]);
        $password = Str::password(16, symbols: false);
        $u = PlatformUser::create(['email' => strtolower($d['email'])] + $d + ['password' => $password]);
        $this->audit('team', 'Added '.$u->email.' as '.$u->role);

        return ['ok' => true, 'id' => $u->id, 'temporary_password' => $password];
    }

    public function updateUser(Request $request, int $id)
    {
        $this->allow('staff');
        $u = PlatformUser::findOrFail($id);
        $d = $request->validate(['name' => ['sometimes', 'required', 'string', 'max:120'], 'role' => ['sometimes', Rule::in(PlatformUser::ROLES)], 'is_active' => ['sometimes', 'boolean'],
            'reset_two_factor' => ['sometimes', 'boolean'], 'reset_password' => ['sometimes', 'boolean']]);
        $loses = (isset($d['role']) && $d['role'] !== 'owner') || (isset($d['is_active']) && ! $d['is_active']);
        if ($u->role === 'owner' && $loses && ! PlatformUser::where('role', 'owner')->where('is_active', true)->where('id', '!=', $u->id)->exists()) {
            abort(422, 'There must always be at least one active owner.');
        }
        abort_if($u->is($this->me()) && $loses, 422, 'You can’t remove your own access. Ask another owner.');
        $u->update(array_intersect_key($d, array_flip(['name', 'role', 'is_active'])));
        $out = ['ok' => true];
        if ($request->boolean('reset_two_factor')) {
            $u->update(['two_factor_secret' => null, 'two_factor_confirmed_at' => null]);
        }
        if ($request->boolean('reset_password')) {
            $out['temporary_password'] = Str::password(16, symbols: false);
            $u->update(['password' => $out['temporary_password']]);
        }
        $this->audit('team', 'Changed '.$u->email.': '.implode(', ', array_map(fn ($k) => match ($k) {
            'is_active' => $u->is_active ? 'access restored' : 'access removed', 'role' => 'role '.$u->role, 'reset_two_factor' => 'two-factor reset', 'reset_password' => 'password reset', default => $k,
        }, array_keys($d))));

        return $out;
    }
}
