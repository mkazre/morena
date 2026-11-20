<?php

namespace App\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Client;
use App\Models\Listing;
use App\Models\Setting;
use App\Models\User;
use App\Platform\Tenancy;
use Illuminate\Support\Facades\DB;

/** GET /api/v1/getting-started — a new agency's set-up checklist (admins). */
class GettingStartedController extends Controller
{
    public function show(Tenancy $tenancy)
    {
        $s = Setting::current();
        $t = $tenancy->current();
        $steps = [
            ['key' => 'brand', 'title' => 'Add your logo and colours', 'about' => 'Your brand on every page, email, report, business card and the app.', 'href' => '../admin/Settings.html', 'done' => (bool) ($s->logo_path || $s->brand_color)],
            ['key' => 'company', 'title' => 'Check your company details', 'about' => 'Company name, VAT number and branches — used on invoices and documents.', 'href' => '../admin/Settings.html', 'done' => (bool) $s->vat_number && Branch::exists()],
            ['key' => 'team', 'title' => 'Invite your team', 'about' => 'Add agents, managers and admin staff. Each gets an email to set a password.', 'href' => '../hr/StaffDirectory.html', 'done' => User::count() > 1],
            ['key' => 'pipeline', 'title' => 'Set up your pipeline and commission', 'about' => 'Your deal stages, commission split and tiers.', 'href' => '../sales/PipelineSettings.html', 'done' => $t?->provisioned_at && DB::table('pipeline_stages')->where('updated_at', '>', $t->provisioned_at->copy()->addMinutes(5))->exists()],
            ['key' => 'listings', 'title' => 'Bring in your listings', 'about' => 'Add or import your current stock — it feeds Property Insights and business cards.', 'href' => '../sales/Listings.html', 'done' => Listing::exists()],
            ['key' => 'clients', 'title' => 'Import your clients', 'about' => 'Buyers, sellers and landlords from a spreadsheet or your old CRM.', 'href' => '../sales/Clients.html', 'done' => Client::exists()],
            ['key' => 'mobile', 'title' => 'Get the mobile app', 'about' => 'Install the app and enter your workspace address: '.($t?->slug ?? ''), 'href' => '../work/Security.html', 'done' => DB::table('personal_access_tokens')->exists()],
            ['key' => 'billing', 'title' => 'Choose your plan', 'about' => 'Pick a package and save a card before your trial ends.', 'href' => '../admin/Billing.html', 'done' => (bool) $t?->payfast_token],
        ];

        return ['steps' => $steps, 'done' => collect($steps)->where('done', true)->count(), 'total' => count($steps),
            'workspace' => $t?->host(), 'trial_ends_at' => $t?->trial_ends_at?->toIso8601String()];
    }
}
