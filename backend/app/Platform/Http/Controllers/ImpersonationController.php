<?php

namespace App\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Platform\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** GET /platform-sso?token=… inside an agency: a one-time support sign-in made in the platform console. */
class ImpersonationController extends Controller
{
    public function enter(Request $request, Tenancy $tenancy)
    {
        $tenant = $tenancy->current();
        abort_unless($tenant, 404);
        $row = DB::connection('central')->table('impersonations')->where('token_hash', hash('sha256', (string) $request->query('token')))
            ->where('tenant_id', $tenant->id)->whereNull('used_at')->where('expires_at', '>', now())->first();
        abort_unless($row, 403, 'This support link has expired or was already used.');
        DB::connection('central')->table('impersonations')->where('id', $row->id)->update(['used_at' => now()]);

        $admin = User::role('admin')->where('status', '!=', 'suspended')->orderByRaw("status = 'active' desc")->orderBy('id')->firstOrFail();
        Auth::guard('web')->login($admin);
        $request->session()->regenerate();
        $request->session()->put('impersonated_by', $row->platform_user_id);
        $by = DB::connection('central')->table('platform_users')->where('id', $row->platform_user_id)->value('email');
        AuditLog::write('login', 'Support sign-in by '.config('platform.product_name').' ('.$by.'): '.$row->reason, $admin);

        return redirect('/admin/Dashboard.html');
    }
}
