<?php

namespace App\Http\Controllers;

use App\Models\AgentCard;
use App\Models\Insights\Report;
use App\Models\Lead;
use App\Models\Setting;
use App\Models\User;
use App\Services\Insights\Geocoder;
use App\Services\Insights\Market;
use App\Services\Insights\PropertyResolver;
use App\Services\Insights\Reports;
use App\Services\Mailer;
use App\Services\Notifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Public Property Insights pages: shared report links, and the "What's my home worth?" widget that creates seller leads. */
class InsightsPublicController extends Controller
{
    /** GET /insights/r/{token} — a shared, branded report (opens counted, like business-card stats). */
    public function report(Request $request, string $token)
    {
        $report = Report::where('token', $token)->first();
        if (! $report) {
            return response()->view('insights.missing', ['s' => Setting::current()], 404);
        }
        $bot = (bool) preg_match('/bot|crawl|spider|preview|facebookexternalhit|whatsapp|slack|telegram|discord/i', (string) $request->userAgent());
        if (! $request->boolean('preview') && ! $bot && ! $request->user()) {
            $report->increment('views');
            $report->forceFill(['last_viewed_at' => now()])->save();
        }

        return response()->view('insights.report', ['r' => $report, 'x' => $report->snapshot, 's' => Setting::current(),
            'mapStyle' => config('insights.map_style')])->header('Cache-Control', 'no-store');
    }

    /** GET /insights/worth?agent={card slug} — embeddable valuation widget (website, business card, QR boards). */
    public function worth(Request $request)
    {
        $card = $request->filled('agent') ? AgentCard::where('slug', $request->string('agent'))->first() : null;

        return response()->view('insights.worth', ['s' => Setting::current(), 'card' => $card?->isLive() ? $card : null,
            'token' => Crypt::encryptString((string) time()), 'types' => \App\Models\Listing::PROPERTY_TYPES]);
    }

    /** POST /insights/worth — instant estimate range, a saved valuation report, and a seller lead for the agent. */
    public function estimate(Request $request, Geocoder $geo, PropertyResolver $resolver, Reports $reports, Market $market, Notifier $notifier, Mailer $mailer)
    {
        $loadedAt = rescue(fn () => (int) Crypt::decryptString((string) $request->input('t')), 0, report: false);
        if (filled($request->input('company_url')) || ! $loadedAt || time() - $loadedAt < 3) {
            return response()->json(['ok' => false, 'message' => 'Please try again.'], 422);
        }
        $d = $request->validate([
            'address' => ['required', 'string', 'max:200'], 'suburb' => ['required', 'string', 'max:120'],
            'property_type' => ['required', Rule::in(array_keys(\App\Models\Listing::PROPERTY_TYPES))],
            'beds' => ['nullable', 'integer', 'between:0,20'], 'floor_m2' => ['nullable', 'integer', 'between:10,5000'],
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'required_without:email', 'string', 'max:30', 'regex:/^[0-9 +()\-]{7,30}$/'],
            'email' => ['nullable', 'required_without:phone', 'email', 'max:255'],
            'selling' => ['nullable', Rule::in(['now', '3m', '12m', 'curious'])], 'marketing' => ['nullable', 'boolean'],
            'agent' => ['nullable', 'string', 'max:80'],
        ], ['phone.required_without' => 'Please give a phone number or an email address.', 'email.required_without' => 'Please give a phone number or an email address.']);

        $hit = $geo->geocode($d['address'].', '.$d['suburb'].', South Africa');
        $p = $resolver->resolve(['address' => $d['address'], 'suburb' => $d['suburb'], 'lat' => $hit['lat'] ?? null, 'lng' => $hit['lng'] ?? null,
            'town' => $hit['town'] ?? null, 'province' => $hit['province'] ?? null, 'geo_source' => $hit['source'] ?? null,
            'property_type' => $d['property_type'], 'beds' => $d['beds'] ?? null, 'floor_m2' => $d['floor_m2'] ?? null], 'widget');
        $v = $market->valuation(['lat' => $p->lat, 'lng' => $p->lng, 'suburb' => $p->suburb, 'property_type' => $d['property_type'],
            'beds' => $d['beds'] ?? $p->beds, 'floor_m2' => $d['floor_m2'] ?? $p->floor_m2, 'scheme_id' => $p->scheme_id], $p);

        // The agent: the card's owner, else the agent with most listings in that suburb, else the first admin.
        $card = filled($d['agent'] ?? null) ? AgentCard::where('slug', $d['agent'])->first() : null;
        $staff = $card?->isLive() ? $card->staff : null;
        $staff ??= \App\Models\Staff::active()->whereHas('user', fn ($u) => $u->where('status', 'active'))
            ->withCount(['listings' => fn ($l) => $l->where('suburb', 'like', '%'.$d['suburb'].'%')])->orderByDesc('listings_count')->first();
        $owner = $staff?->user ?? User::role('admin')->first();

        $when = ['now' => 'Ready to sell now', '3m' => 'Selling in the next 3 months', '12m' => 'Selling within a year', 'curious' => 'Just curious'][$d['selling'] ?? 'curious'];
        $range = $v['estimate'] ? 'R'.number_format($v['low'] / 1e6, 2).'m – R'.number_format($v['high'] / 1e6, 2).'m' : 'not enough data for an instant range';
        $report = $owner ? $reports->save('valuation', 'Valuation — '.$p->label(), $reports->property($p) + ['agent' => [
            'name' => $owner->name, 'phone' => $owner->phone, 'email' => $owner->email, 'company' => Setting::current()->company_name]], $owner) : null;

        $lead = Lead::create([
            'name' => $d['name'], 'phone' => $d['phone'] ?? null, 'email' => $d['email'] ?? null, 'source' => 'valuation',
            'interest_description' => mb_substr('Sell · '.$p->label().' · instant estimate '.$range, 0, 255),
            'enquiry' => "Requested a home valuation on ".now()->format('j M Y H:i').".\nProperty: ".$p->label()."\nType: ".(\App\Models\Listing::PROPERTY_TYPES[$d['property_type']])
                .(isset($d['beds']) ? "\nBedrooms: ".$d['beds'] : '').(isset($d['floor_m2']) ? "\nFloor size: ".$d['floor_m2'].'m²' : '')
                ."\nInstant estimate: ".$range."\nTimeline: ".$when.($report ? "\nFull report: ".$report->url() : ''),
            'assigned_agent_id' => $staff?->id, 'marketing_consent' => (bool) ($d['marketing'] ?? false), 'consent_source' => 'Home valuation widget',
        ]);
        if ($report) {
            $report->update(['lead_id' => $lead->id]);
        }
        $card?->track('lead');
        if ($owner) {
            $page = $owner->hasRole('agent') ? '/portal/MyLeads.html' : '/sales/Leads.html';
            $notifier->send($owner, 'lead', 'New seller lead: '.$lead->name.' wants a valuation', $p->label().' · '.$when, $page);
            $mailer->send($owner->email, 'New valuation request — '.$p->label(),
                'Hi '.strtok($owner->name, ' ').",\n\n{$lead->name} asked what their home is worth.\n\n{$lead->enquiry}\n\nPhone: ".($lead->phone ?? '—')."\nEmail: ".($lead->email ?? '—')
                ."\n\nSellers who get a call within the hour are far more likely to list — call them now.", $lead, null, $lead->email,
                ['heading' => 'New seller lead', 'actionUrl' => $report?->url() ?? url($page), 'actionText' => $report ? 'Open the valuation report' : 'Open my leads']);
        }

        return ['ok' => true, 'estimate' => $v['estimate'] ? ['low' => $v['low'], 'high' => $v['high'], 'confidence' => $v['confidence_label'], 'comparables' => count($v['comparables'])] : null,
            'message' => 'Thank you, '.Str::before($d['name'], ' ').'! '.($owner ? strtok($owner->name, ' ') : 'An agent').' will contact you with a full, personal valuation.'];
    }
}
