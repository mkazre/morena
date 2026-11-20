<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public const ROLES = ['admin', 'branch_manager', 'hr', 'finance', 'agent', 'landlord', 'tenant'];

    public function index()
    {
        $users = User::with(['roles', 'branch'])->orderBy('name')->get();

        return ['data' => $users->map(fn (User $u) => $this->present($u))];
    }

    /** POST /users/invite — creates the account and emails a set-password link. */
    public function invite(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:30'],
            'role' => ['required', Rule::in(self::ROLES)],
            'branch_id' => ['nullable', 'exists:branches,id'],
        ]);
        app(\App\Platform\Entitlements::class)->ensure('users');
        $user = User::create([...collect($data)->except('role')->all(), 'status' => 'invited']);
        $user->assignRole($data['role']);
        Password::broker()->sendResetLink(['email' => $user->email]);

        return $this->present($user->load(['roles', 'branch']));
    }

    public function updateRole(Request $request, User $user)
    {
        $data = $request->validate([
            'role' => ['sometimes', Rule::in(self::ROLES)],
            'status' => ['sometimes', Rule::in(['active', 'suspended'])],
            'branch_id' => ['nullable', 'exists:branches,id'],
            'unlock' => ['sometimes', 'boolean'], 'reset_two_factor' => ['sometimes', 'boolean'],
        ]);
        abort_if($user->is($request->user()) && (($data['role'] ?? 'admin') !== 'admin' || ($data['status'] ?? 'active') !== 'active'),
            422, 'You cannot remove your own admin access.');

        if (isset($data['role'])) {
            $user->syncRoles([$data['role']]);
        }
        $user->update(collect($data)->only(['status', 'branch_id'])->all());
        if ($request->boolean('unlock')) {
            $user->forceFill(['failed_logins' => 0, 'locked_until' => null])->save();
            AuditLog::write('unlocked', 'Account unlocked by '.$request->user()->name, $user);
        }
        if ($request->boolean('reset_two_factor')) { // lost phone: they sign in with the password and enrol again
            $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null])->save();
            AuditLog::write('2fa_reset', 'Two-factor reset by '.$request->user()->name, $user);
        }

        return $this->present($user->fresh(['roles', 'branch']));
    }

    private function present(User $u): array
    {
        return [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'role' => $u->primaryRole(),
            'branch' => $u->branch?->name,
            'branch_id' => $u->branch_id,
            'last_login_at' => $u->last_login_at?->toIso8601String(),
            'status' => $u->status,
            'two_factor_enabled' => (bool) $u->two_factor_confirmed_at,
            'locked' => (bool) $u->locked_until?->isFuture(),
        ];
    }
}
