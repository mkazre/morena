<?php

namespace App\Platform\Http\Controllers\Console;

use App\Platform\Health;
use App\Platform\Models\Invoice;
use App\Platform\Models\Plan;
use App\Platform\Models\Tenant;
use App\Platform\Models\TenantEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The first page of the console, and search across everything. */
class DashboardController extends Base
{
    public const PAYING = ['active', 'past_due', 'suspended'];

    public function dashboard()
    {
        $all = Tenant::with('plan')->get();
        $paying = $all->whereIn('status', self::PAYING);
        $mrr = $paying->sum(fn ($t) => $t->monthlyCents()) / 100;
        $since = now()->subDays(30);
        $cancelled = $this->central('tenant_events')->whereIn('type', ['cancelled', 'status.cancelled', 'console.cancel'])->where('created_at', '>=', $since)->distinct()->count('tenant_id');
        // Trials that ended in the last 90 days: how many pay now?
        $ended = $all->filter(fn ($t) => $t->trial_ends_at && $t->trial_ends_at->between(now()->subDays(90), now()));
        $converted = $ended->filter(fn ($t) => $t->current_period_end || $t->status === 'active')->count();
        $months = collect(range(11, 0))->map(fn ($i) => now()->startOfMonth()->subMonths($i));
        $paid = Invoice::where('status', 'paid')->where('paid_at', '>=', $months->first())->get(['total_cents', 'paid_at']);

        return [
            'counts' => Tenant::select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status'),
            'mrr' => round($mrr, 2), 'arr' => round($mrr * 12, 2), 'arpu' => $paying->count() ? round($mrr / $paying->count(), 2) : 0, 'paying' => $paying->count(),
            'signups_30d' => $all->where('created_at', '>=', $since)->count(),
            'signups_prev_30d' => $all->filter(fn ($t) => $t->created_at->between(now()->subDays(60), $since))->count(),
            'cancelled_30d' => $cancelled,
            'churn' => $paying->count() + $cancelled ? round($cancelled / ($paying->count() + $cancelled) * 100, 1) : 0,
            'conversion' => $ended->count() ? round($converted / $ended->count() * 100) : null,
            'open_invoices' => ['count' => Invoice::where('status', 'open')->count(), 'total' => Invoice::where('status', 'open')->sum('total_cents') / 100],
            'trials_ending' => $all->filter(fn ($t) => $t->status === 'trialing' && $t->trial_ends_at?->between(now(), now()->addDays(7)))->sortBy('trial_ends_at')
                ->map(fn ($t) => $t->only(['id', 'name', 'slug']) + ['trial_ends_at' => self::iso($t->trial_ends_at), 'card' => (bool) $t->payfast_token])->values(),
            'revenue' => $months->map(fn ($m) => ['month' => $m->format('M Y'), 'total' => $paid->filter(fn ($i) => $i->paid_at->isSameMonth($m))->sum('total_cents') / 100]),
            'growth' => $months->map(fn ($m) => ['month' => $m->format('M Y'), 'total' => $all->filter(fn ($t) => $t->created_at->lte($m->copy()->endOfMonth()) && $t->provisioned_at)->count(),
                'new' => $all->filter(fn ($t) => $t->created_at->isSameMonth($m))->count()]),
            'by_plan' => Plan::orderBy('sort')->get()->map(fn ($p) => ['name' => $p->name, 'agencies' => $all->where('plan_id', $p->id)->whereIn('status', Tenant::OPEN)->count(),
                'mrr' => round($paying->where('plan_id', $p->id)->sum(fn ($t) => $t->monthlyCents()) / 100, 2)]),
            'new_leads' => $this->central('platform_leads')->where('status', 'new')->count(),
            'follow_ups' => $this->central('platform_leads')->whereNotIn('status', ['won', 'lost'])->whereDate('follow_up_on', '<=', now()->toDateString())->count(),
            'new_applications' => $this->me()->can_('applicants') ? rescue(fn () => \App\Platform\Site\Application::where('stage', 'new')->count(), 0, false) : 0,
            'attention' => $this->attention($all),
            'activity' => TenantEvent::with('tenant:id,name')->where('type', 'not like', 'step.%')->where('type', 'not like', 'notice.%')->whereNotIn('type', ['backup'])->latest('id')->limit(12)->get()
                ->map(fn ($e) => ['type' => $e->type, 'message' => $e->message, 'tenant' => $e->tenant?->only(['id', 'name']), 'at' => self::iso($e->created_at)]),
        ];
    }

    /** What someone should do something about, most urgent first. */
    private function attention($all): array
    {
        $out = [];
        $add = function (string $tone, string $icon, string $text, string $href) use (&$out) {
            $out[] = compact('tone', 'icon', 'text', 'href');
        };
        foreach ($all->where('status', 'failed') as $t) {
            $add('danger', 'alert', $t->name.' could not be set up', '#/agencies/'.$t->id);
        }
        foreach ($all->whereIn('status', ['past_due', 'suspended', 'locked'])->sortBy('past_due_since') as $t) {
            $days = $t->past_due_since ? (int) $t->past_due_since->diffInDays(now()) : 0;
            $add($t->status === 'past_due' ? 'warn' : 'danger', 'wallet', $t->name.' is '.['past_due' => 'overdue', 'suspended' => 'read-only', 'locked' => 'locked'][$t->status].($days ? ' ('.$days.' day'.($days === 1 ? '' : 's').')' : ''), '#/agencies/'.$t->id.'/billing');
        }
        $min = Health::heartbeatMinutes();
        if ($min === null || $min >= 15) {
            $add('danger', 'clock', $min === null ? 'The scheduler has never run — check the cron job' : 'The scheduler last ran '.$min.' minutes ago', '#/system');
        }
        if ($n = rescue(fn () => $this->central('failed_jobs')->count(), 0, false)) {
            $add('warn', 'refresh', $n.' background job'.($n === 1 ? '' : 's').' failed', '#/system/jobs');
        }
        if ($n = $this->central('platform_leads')->where('status', 'new')->count()) {
            $add('info', 'inbox', $n.' new sales lead'.($n === 1 ? '' : 's'), '#/leads');
        }

        if ($this->me()->can_('applicants') && $n = rescue(fn () => \App\Platform\Site\Application::where('stage', 'new')->count(), 0, false)) {
            $add('info', 'certifications', $n.' new job application'.($n === 1 ? '' : 's'), '#/careers/applications');
        }

        return array_slice($out, 0, 12);
    }

    /** GET search?q= — agencies, invoices and leads. */
    public function search(Request $request)
    {
        $q = trim((string) $request->query('q'));
        if (mb_strlen($q) < 2) {
            return ['results' => []];
        }
        $like = '%'.$q.'%';
        $agencies = Tenant::where(fn ($w) => $w->where('name', 'like', $like)->orWhere('slug', 'like', $like)->orWhere('email', 'like', $like))->limit(6)->get()
            ->map(fn ($t) => ['kind' => 'Agency', 'icon' => 'building', 'title' => $t->name, 'sub' => $t->host(), 'href' => '#/agencies/'.$t->id]);
        $invoices = Invoice::with('tenant:id,name')->where('number', 'like', $like)->limit(4)->get()
            ->map(fn ($i) => ['kind' => 'Invoice', 'icon' => 'receipt', 'title' => $i->number, 'sub' => $i->tenant?->name, 'href' => '#/agencies/'.$i->tenant_id.'/billing']);
        $leads = $this->central('platform_leads')->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('email', 'like', $like)->orWhere('company', 'like', $like))->limit(5)->get()
            ->map(fn ($l) => ['kind' => 'Lead', 'icon' => 'leads', 'title' => $l->company ?: $l->name ?: $l->email, 'sub' => $l->email, 'href' => '#/leads/'.$l->id]);

        $articles = \App\Platform\Site\Article::where('title', 'like', $like)->limit(6)->get()
            ->map(fn ($a) => ['kind' => $a->area === 'blog' ? 'Post' : 'Help', 'icon' => $a->area === 'blog' ? 'library' : 'documents', 'title' => $a->title, 'sub' => ucfirst($a->state()), 'href' => '#/'.$a->area.'/'.$a->id]);
        $jobs = \App\Platform\Site\Job::where('title', 'like', $like)->limit(3)->get()
            ->map(fn ($j) => ['kind' => 'Job', 'icon' => 'certifications', 'title' => $j->title, 'sub' => $j->location, 'href' => '#/careers/'.$j->id]);

        return ['results' => $agencies->concat($invoices)->concat($leads)->concat($articles)->concat($jobs)->values()];
    }
}
