<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\Listing;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Show-day sign-in. The agent prints or shows the listing's QR code at the door; visitors sign in on their phone
 * (name, phone, email, buying position, POPIA consent) and become leads for the listing agent — no paper register.
 */
class ShowdayController extends Controller
{
    /** GET /api/v1/listings/{listing}/showday — the link (made on first use) and today's sign-ins. */
    public function link(Request $request, Listing $listing)
    {
        $user = $request->user();
        abort_if($user->hasRole('agent') && ! $user->hasAnyRole(['admin', 'branch_manager']) && $listing->agent_id !== $user->staff?->id, 403, 'This listing belongs to another agent.');
        if (! $listing->showday_token) {
            $listing->forceFill(['showday_token' => Str::random(32)])->save();
        }
        $visitors = Lead::where('source', 'showday')->where('interest_description', 'like', 'Show day: '.$listing->title.'%')
            ->latest()->limit(100)->get(['id', 'name', 'phone', 'email', 'created_at', 'status']);

        return ['url' => url('/showday/'.$listing->showday_token), 'listing' => $listing->title, 'visitors' => $visitors];
    }

    public function show(string $token)
    {
        $listing = Listing::where('showday_token', $token)->firstOrFail();

        return view('showday', ['listing' => $listing, 's' => Setting::current(), 'done' => session('showday_done') === $listing->id, 'started' => now()->timestamp]);
    }

    /** POST /showday/{token} — public; honeypot + timing + rate limit (like the business card form). */
    public function store(Request $request, string $token)
    {
        $listing = Listing::where('showday_token', $token)->firstOrFail();
        if ($request->filled('website') || (now()->timestamp - (int) $request->input('t')) < 3) {
            return back()->with('showday_done', $listing->id); // bots: pretend it worked
        }
        $d = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'phone' => ['required_without:email', 'nullable', 'string', 'max:30'],
            'email' => ['required_without:phone', 'nullable', 'email', 'max:190'], 'position' => ['nullable', 'string', 'max:60'],
            'consent' => ['nullable', 'boolean'],
        ], ['phone.required_without' => 'Please give a phone number or an email address.', 'email.required_without' => 'Please give a phone number or an email address.']);
        Lead::create(['name' => $d['name'], 'phone' => $d['phone'] ?? null, 'email' => $d['email'] ?? null, 'source' => 'showday',
            'assigned_agent_id' => $listing->agent_id, 'marketing_consent' => (bool) ($d['consent'] ?? false),
            'interest_description' => 'Show day: '.$listing->title.($d['position'] ?? null ? ' — '.$d['position'] : '')]);
        if ($listing->agent_id && ($agent = \App\Models\Staff::find($listing->agent_id))) {
            app(\App\Services\Notifier::class)->send($agent->user_id, 'lead', $d['name'].' signed in at your show day', $listing->title, '/sales/Leads.html?search='.rawurlencode($d['name']));
        }

        return back()->with('showday_done', $listing->id);
    }
}
