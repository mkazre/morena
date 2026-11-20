<?php

namespace App\Platform\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

/** Our own staff in the platform console (central domain, 2FA required). */
class PlatformUser extends Authenticatable
{
    protected $connection = 'central';

    protected $guarded = ['id'];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret'];

    public const ROLES = ['owner', 'support', 'finance'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'two_factor_secret' => 'encrypted', 'two_factor_confirmed_at' => 'datetime', 'last_login_at' => 'datetime'];
    }

    public function can_($what): bool
    {
        return match ($what) {
            'billing' => in_array($this->role, ['owner', 'finance'], true),
            'support' => in_array($this->role, ['owner', 'support'], true),
            'plans', 'staff' => $this->role === 'owner',
            default => false,
        };
    }
}
