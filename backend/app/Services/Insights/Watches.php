<?php

namespace App\Services\Insights;

use App\Models\Insights\MarketListing;
use App\Models\Insights\Property;
use App\Models\Insights\Transfer;
use App\Models\Insights\Watch;
use App\Models\User;
use App\Services\Mailer;
use App\Services\Notifier;

/** Farming areas: each agent's suburbs / drawn area, with a weekly "what changed" email and bell notification. */
class Watches
{
    public function __construct(private Mailer $mailer, private Notifier $notifier) {}

    /** Properties inside a watch (suburb list and/or drawn polygon). */
    public function propertyIds(Watch $w)
    {
        $suburbs = array_map([Geo::class, 'suburb'], $w->suburbs ?? []);
        $geometry = $w->geometry ? json_decode($w->geometry, true) : null;
        $q = Property::query();
        if ($geometry) {
            [$bbox] = Geo::bounds($geometry);
            $inPoly = Property::whereBetween('lng', [$bbox[0], $bbox[2]])->whereBetween('lat', [$bbox[1], $bbox[3]])->get(['id', 'lat', 'lng'])
                ->filter(fn ($p) => Geo::inside((float) $p->lat, (float) $p->lng, $geometry))->pluck('id');
            if (! $suburbs) {
                return $inPoly;
            }

            return $inPoly->merge(Property::whereIn('suburb', $suburbs)->pluck('id'))->unique()->values();
        }

        return $q->whereIn('suburb', $suburbs)->pluck('id');
    }

    /** What changed since a date: new sales, new listings and price drops. */
    public function changes(Watch $w, $since): array
    {
        $ids = $this->propertyIds($w);
        $props = Property::whereIn('id', $ids)->get()->keyBy('id');
        $label = fn ($id) => $props[$id]?->label() ?? 'Property';
        $sales = Transfer::whereIn('property_id', $ids)->where('created_at', '>=', $since)->orderByDesc('sale_date')->get();
        $new = MarketListing::whereIn('property_id', $ids)->where('listing_type', 'sale')->where('created_at', '>=', $since)->get();
        $drops = MarketListing::whereIn('property_id', $ids)->where('listing_type', 'sale')->where('status', 'active')->where('updated_at', '>=', $since)
            ->where('price_changes', '>', 0)->whereColumn('asking_price', '<', 'first_price')->get();
        $longHeld = Property::whereIn('id', $ids)->whereNotNull('last_sale_date')->where('last_sale_date', '<=', now()->subYears(config('insights.likely_to_sell_years')))->count();

        return [
            'properties' => $ids->count(), 'long_held' => $longHeld,
            'sales' => $sales->map(fn ($s) => ['property' => $label($s->property_id), 'price' => $s->price, 'date' => $s->sale_date->toDateString(), 'property_id' => $s->property_id])->all(),
            'new_listings' => $new->map(fn ($l) => ['property' => $label($l->property_id), 'price' => $l->asking_price, 'property_id' => $l->property_id])->all(),
            'price_drops' => $drops->map(fn ($l) => ['property' => $label($l->property_id), 'from' => $l->first_price, 'to' => $l->asking_price, 'property_id' => $l->property_id])->all(),
        ];
    }

    public function sendDue(): int
    {
        $n = 0;
        foreach (Watch::where('email_weekly', true)->where(fn ($q) => $q->whereNull('last_sent_at')->orWhere('last_sent_at', '<=', now()->subDays(6)))->get() as $w) {
            $user = User::find($w->user_id);
            if (! $user || $user->status === 'suspended') {
                continue;
            }
            $c = $this->changes($w, $w->last_sent_at ?? now()->subWeek());
            $w->forceFill(['last_sent_at' => now()])->save();
            if (! $c['sales'] && ! $c['new_listings'] && ! $c['price_drops']) {
                continue;
            }
            $r = fn ($v) => 'R'.number_format((float) $v, 0, '.', ' ');
            $lines = [];
            if ($c['sales']) {
                $lines[] = "New sales recorded:\n".collect($c['sales'])->take(10)->map(fn ($s) => '• '.$s['property'].' — '.$r($s['price']).' ('.$s['date'].')')->implode("\n");
            }
            if ($c['new_listings']) {
                $lines[] = "New on the market:\n".collect($c['new_listings'])->take(10)->map(fn ($s) => '• '.$s['property'].' — '.$r($s['price']))->implode("\n");
            }
            if ($c['price_drops']) {
                $lines[] = "Price reductions:\n".collect($c['price_drops'])->take(10)->map(fn ($s) => '• '.$s['property'].' — '.$r($s['from']).' → '.$r($s['to']))->implode("\n");
            }
            $summary = count($c['sales']).' sales, '.count($c['new_listings']).' new listings, '.count($c['price_drops']).' price drops';
            $this->notifier->send($user, 'insights', 'Your area this week: '.$w->name, $summary, '/insights/Explore.html?watch='.$w->id);
            $this->mailer->send($user->email, 'This week in '.$w->name.' — '.$summary,
                'Hi '.strtok($user->name, ' ').",\n\nHere's what changed in your farming area \"{$w->name}\" this week.\n\n".implode("\n\n", $lines)
                ."\n\n{$c['long_held']} homes in this area have had the same owner for ".config('insights.likely_to_sell_years')."+ years — see them on the prospecting map: "
                .url('/insights/Explore.html?watch='.$w->id));
            $n++;
        }

        return $n;
    }
}
