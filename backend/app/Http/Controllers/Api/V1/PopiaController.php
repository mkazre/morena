<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Lead;
use App\Models\Setting;
use App\Models\User;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * POPIA centre (admins): the Information Officer, consent at a glance, data-subject requests (access, correction,
 * deletion, objection — 30 days to answer), the breach register, and "what do we hold about this person?".
 */
class PopiaController extends Controller
{
    public const KINDS = ['access' => 'See their information', 'correction' => 'Correct their information', 'deletion' => 'Delete their information',
        'objection' => 'Object to processing', 'withdraw_consent' => 'Withdraw marketing consent'];

    public function index()
    {
        $s = Setting::current();
        $requests = DB::table('popia_requests')->orderByRaw("status in ('done','declined')")->orderBy('due_on')->limit(200)->get();

        return [
            'officer' => ['name' => $s->information_officer_name, 'email' => $s->information_officer_email, 'phone' => $s->information_officer_phone,
                'registered_on' => $s->information_officer_registered_on],
            'consent' => [
                'leads' => ['total' => Lead::count(), 'consented' => Lead::where('marketing_consent', true)->count()],
                'clients' => ['total' => Client::count(), 'consented' => Client::where('marketing_consent', true)->whereNull('opted_out_at')->count(),
                    'opted_out' => Client::whereNotNull('opted_out_at')->count()],
            ],
            'requests' => $requests, 'kinds' => self::KINDS,
            'overdue' => $requests->filter(fn ($r) => in_array($r->status, ['open', 'in_progress'], true) && $r->due_on < now()->toDateString())->count(),
            'breaches' => DB::table('popia_breaches')->orderByDesc('discovered_at')->limit(100)->get(),
        ];
    }

    public function officer(Request $request)
    {
        $d = $request->validate(['name' => ['nullable', 'string', 'max:120'], 'email' => ['nullable', 'email'], 'phone' => ['nullable', 'string', 'max:30'],
            'registered_on' => ['nullable', 'date']]);
        Setting::current()->update(['information_officer_name' => $d['name'] ?? null, 'information_officer_email' => $d['email'] ?? null,
            'information_officer_phone' => $d['phone'] ?? null, 'information_officer_registered_on' => $d['registered_on'] ?? null]);

        return $this->index();
    }

    public function storeRequest(Request $request)
    {
        $d = $request->validate(['kind' => ['required', Rule::in(array_keys(self::KINDS))], 'requester_name' => ['required', 'string', 'max:120'],
            'email' => ['nullable', 'email'], 'phone' => ['nullable', 'string', 'max:30'], 'details' => ['nullable', 'string', 'max:4000'], 'received_on' => ['nullable', 'date']]);
        $received = isset($d['received_on']) ? \Illuminate\Support\Carbon::parse($d['received_on']) : now();
        $id = DB::table('popia_requests')->insertGetId($d + ['received_on' => $received->toDateString(), 'due_on' => $received->copy()->addDays(30)->toDateString(),
            'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        AuditLog::write('settings', 'POPIA request logged: '.self::KINDS[$d['kind']].' — '.$d['requester_name']);

        return DB::table('popia_requests')->find($id);
    }

    public function updateRequest(Request $request, int $id)
    {
        $d = $request->validate(['status' => ['required', Rule::in(['open', 'in_progress', 'done', 'declined'])], 'outcome' => ['nullable', 'string', 'max:4000']]);
        abort_if(in_array($d['status'], ['done', 'declined'], true) && empty($d['outcome']), 422, 'Write down what was done (or why it was declined) before closing.');
        DB::table('popia_requests')->where('id', $id)->update($d + ['handled_by' => $request->user()->id,
            'closed_at' => in_array($d['status'], ['done', 'declined'], true) ? now() : null, 'updated_at' => now()]);
        // Withdrawn consent / objection: stop marketing to them straight away.
        $r = DB::table('popia_requests')->find($id);
        if ($r && $d['status'] === 'done' && in_array($r->kind, ['withdraw_consent', 'objection'], true)) {
            $match = fn ($q) => $q->where(fn ($w) => $w->when($r->email, fn ($x) => $x->orWhere('email', $r->email))->when($r->phone, fn ($x) => $x->orWhere('phone', $r->phone)));
            if ($r->email || $r->phone) {
                Lead::where($match)->update(['marketing_consent' => false]);
                Client::where($match)->whereNull('opted_out_at')->update(['opted_out_at' => now(), 'marketing_consent' => false]);
            }
        }

        return $r;
    }

    public function storeBreach(Request $request)
    {
        $d = $this->breach($request);
        $id = DB::table('popia_breaches')->insertGetId($d + ['reported_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);
        AuditLog::write('settings', 'POPIA breach logged: '.$d['title']);

        return DB::table('popia_breaches')->find($id);
    }

    public function updateBreach(Request $request, int $id)
    {
        DB::table('popia_breaches')->where('id', $id)->update($this->breach($request) + ['updated_at' => now()]);

        return DB::table('popia_breaches')->find($id);
    }

    private function breach(Request $request): array
    {
        return $request->validate(['title' => ['required', 'string', 'max:190'], 'description' => ['nullable', 'string', 'max:4000'],
            'severity' => ['required', Rule::in(['low', 'medium', 'high'])], 'people_affected' => ['nullable', 'integer', 'min:0'],
            'discovered_at' => ['required', 'date'], 'contained_at' => ['nullable', 'date'], 'regulator_notified_at' => ['nullable', 'date'],
            'subjects_notified_at' => ['nullable', 'date'], 'actions' => ['nullable', 'string', 'max:4000'], 'status' => ['required', Rule::in(['open', 'closed'])]]);
    }

    /** GET /popia/subject?email=&phone= — everything held about one person (for an access request). */
    public function subject(Request $request)
    {
        $d = $request->validate(['email' => ['required_without:phone', 'nullable', 'email'], 'phone' => ['required_without:email', 'nullable', 'string', 'max:30']]);
        $digits = $d['phone'] ? preg_replace('/\D/', '', $d['phone']) : null;
        // Phones are stored in many formats ("082 111 2222", "+27821112222"): compare the last 9 digits.
        $tail = $digits && strlen($digits) >= 9 ? substr($digits, -9) : null;
        $ids = function (string $model) use ($d, $tail) {
            $ids = ($d['email'] ?? null) ? $model::where('email', $d['email'])->pluck('id')->all() : [];
            if ($tail) {
                foreach ($model::whereNotNull('phone')->select(['id', 'phone'])->cursor() as $row) {
                    if (str_ends_with(preg_replace('/\D/', '', (string) $row->phone), $tail)) {
                        $ids[] = $row->id;
                    }
                }
            }

            return array_unique($ids);
        };
        $match = fn ($model) => fn ($q) => $q->whereIn('id', $ids($model));
        $out = [
            'leads' => Lead::where($match(Lead::class))->get()->map(fn ($l) => $l->only(['id', 'name', 'phone', 'email', 'source', 'status', 'interest_description', 'marketing_consent', 'consent_recorded_at', 'created_at'])),
            'clients' => Client::where($match(Client::class))->get()->map(fn ($c) => collect($c->toArray())->except(['id_number'])->all()),
            'users' => User::where($match(User::class))->get(['id', 'name', 'email', 'phone', 'status', 'created_at']),
        ];
        AuditLog::write('settings', 'POPIA subject search: '.($d['email'] ?? $d['phone']));

        return $out + ['found' => collect($out)->sum(fn ($x) => count($x))];
    }
}
