<?php

namespace App\Platform\Http\Controllers\Console;

use App\Http\Controllers\Controller;
use App\Platform\Models\PlatformUser;
use App\Platform\Models\Tenant;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Platform console API (central domain, our staff only, two-factor required). Every change is written to the audit trail. */
abstract class Base extends Controller
{
    protected function me(): PlatformUser
    {
        return Auth::guard('platform')->user();
    }

    protected function allow(string $what): void
    {
        abort_unless($this->me()->can_($what), 403, 'Your console role can’t do that. Ask an owner.');
    }

    protected function central(string $table)
    {
        return DB::connection('central')->table($table);
    }

    /** Our audit trail, and the agency's own timeline when it is about one. */
    protected function audit(string $event, string $label, ?Tenant $t = null, array $data = []): void
    {
        self::write($this->me(), $event, $label, $t, $data);
    }

    public static function write(?PlatformUser $by, string $event, string $label, ?Tenant $t = null, array $data = []): void
    {
        DB::connection('central')->table('platform_audit')->insert(['platform_user_id' => $by?->id, 'event' => $event, 'label' => mb_substr($label, 0, 250),
            'tenant_id' => $t?->id, 'data' => $data ? json_encode($data) : null, 'ip' => request()->ip(), 'created_at' => now()]);
        $t?->log('console.'.$event, mb_substr($label.($by ? ' — by '.$by->email : ''), 0, 250), $data);
    }

    /** id => name of everyone with a console sign-in. */
    protected function names(): array
    {
        return PlatformUser::pluck('name', 'id')->all();
    }

    /** A moment sent by the browser (UTC), in the app's own time zone as the database keeps it. */
    protected static function moment($v): ?\Illuminate\Support\Carbon
    {
        return $v ? \Illuminate\Support\Carbon::parse($v)->setTimezone(config('app.timezone')) : null;
    }

    protected static function iso($v): ?string
    {
        return $v ? \Illuminate\Support\Carbon::parse($v)->toIso8601String() : null;
    }
}
