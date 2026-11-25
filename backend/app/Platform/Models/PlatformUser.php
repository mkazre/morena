<?php

namespace App\Platform\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

/** Our own staff in the platform console (central domain, 2FA required). */
class PlatformUser extends Authenticatable
{
    protected $connection = 'central';

    protected $guarded = ['id'];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret'];

    public const ROLES = ['owner', 'support', 'finance', 'sales', 'website'];

    /** What each role may change in the console (everyone signed in may look). */
    public const ABILITIES = [
        'owner' => ['agencies', 'support', 'billing', 'plans', 'leads', 'comms', 'system', 'staff', 'settings', 'website', 'applicants'],
        'support' => ['agencies', 'support', 'leads', 'comms', 'website'],
        'finance' => ['billing'],
        'sales' => ['agencies', 'leads'],
        'website' => ['website', 'applicants'],
    ];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'two_factor_secret' => 'encrypted', 'two_factor_confirmed_at' => 'datetime', 'last_login_at' => 'datetime', 'is_active' => 'boolean'];
    }

    public function can_($what): bool
    {
        return in_array($what, self::ABILITIES[$this->role] ?? [], true);
    }
}
