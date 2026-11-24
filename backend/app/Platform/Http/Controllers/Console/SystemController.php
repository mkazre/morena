<?php

namespace App\Platform\Http\Controllers\Console;

use App\Platform\Health;
use App\Platform\Models\Tenant;
use App\Platform\PlatformSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** System health, background jobs, backups, the audit trail and the platform's settings. */
class SystemController extends Base
{
    public const TASKS = [
        'billing:run' => ['Run billing now', 'Trials that ended, renewals, card retries and overdue accounts. It also runs by itself at 08:00.'],
        'tenants:usage' => ['Measure usage now', 'Storage, people and activity of every agency. It also runs by itself at 01:30.'],
        'tenants:directory' => ['Rebuild the sign-in directory', 'Which workspaces an email address belongs to ("find my workspace").'],
    ];

    public function health(Health $health)
    {
        $free = @disk_free_space(base_path());
        $total = @disk_total_space(base_path());

        return ['checks' => $health->checks(), 'heartbeat' => Health::heartbeatMinutes(), 'tasks' => collect(self::TASKS)->map(fn ($t, $k) => ['key' => $k, 'label' => $t[0], 'about' => $t[1]])->values(),
            'facts' => ['Version' => config('morena.version'), 'PHP' => PHP_VERSION, 'Laravel' => app()->version(), 'Environment' => app()->environment(), 'Database' => config('database.connections.central.driver'),
                'Agency databases' => config('platform.databases.driver'), 'Files' => config('filesystems.disks.'.config('filesystems.default').'.driver'), 'Backups' => config('filesystems.disks.backups.driver'),
                'Email' => config('mail.default'), 'PayFast' => config('platform.payfast.sandbox') ? 'sandbox' : 'live', 'Disk free' => $free && $total ? round($free / 1024 ** 3, 1).' of '.round($total / 1024 ** 3).' GB' : '—']];
    }

    public function runTask(Request $request)
    {
        $this->allow('system');
        $task = $request->validate(['task' => ['required', Rule::in(array_keys(self::TASKS))]])['task'];
        $me = $this->me();
        @set_time_limit(600);
        Artisan::call($task);
        $out = trim(Artisan::output());
        self::write($me, 'task', 'Ran '.$task);

        return ['output' => mb_substr($out ?: 'Nothing to do.', 0, 6000)];
    }

    // ---- background jobs --------------------------------------------------------------------------

    public function jobs()
    {
        return ['pending' => $this->central('jobs')->count(), 'oldest' => ($o = $this->central('jobs')->min('created_at')) ? now()->setTimestamp((int) $o)->toIso8601String() : null,
            'failed' => $this->central('failed_jobs')->latest('id')->limit(200)->get()->map(function ($j) {
                $p = json_decode((string) $j->payload, true) ?: [];
                $t = isset($p['tenant_id']) ? Tenant::withTrashed()->find($p['tenant_id']) : null;

                return ['uuid' => $j->uuid, 'name' => class_basename($p['displayName'] ?? 'Job'), 'tenant' => $t?->only(['id', 'name']), 'error' => mb_substr(strtok((string) $j->exception, "\n") ?: '', 0, 300), 'at' => self::iso($j->failed_at)];
            })];
    }

    public function jobAction(Request $request)
    {
        $this->allow('system');
        $d = $request->validate(['do' => ['required', Rule::in(['retry', 'delete'])], 'uuid' => ['required', 'string', 'max:64']]);
        $me = $this->me();
        if ($d['do'] === 'delete') {
            $d['uuid'] === 'all' ? $this->central('failed_jobs')->delete() : $this->central('failed_jobs')->where('uuid', $d['uuid'])->delete();
        } else {
            $rows = $this->central('failed_jobs')->when($d['uuid'] !== 'all', fn ($q) => $q->where('uuid', $d['uuid']))->get();
            foreach ($rows as $r) {
                $this->central('jobs')->insert(['queue' => $r->queue, 'payload' => $r->payload, 'attempts' => 0, 'reserved_at' => null, 'available_at' => time(), 'created_at' => time()]);
                $this->central('failed_jobs')->where('id', $r->id)->delete();
            }
        }
        self::write($me, 'jobs', ($d['do'] === 'retry' ? 'Retried' : 'Deleted').' failed job'.($d['uuid'] === 'all' ? 's (all)' : ''));

        return $this->jobs();
    }

    /** Latest backup of every agency. */
    public function backups()
    {
        $last = $this->central('tenant_events')->where('type', 'backup')->selectRaw('tenant_id, max(created_at) as at')->groupBy('tenant_id')->pluck('at', 'tenant_id');
        $bad = $this->central('tenant_events')->where('type', 'backup.failed')->selectRaw('tenant_id, max(created_at) as at')->groupBy('tenant_id')->pluck('at', 'tenant_id');

        return ['disk' => config('filesystems.disks.backups.driver'), 'data' => Tenant::whereNotNull('provisioned_at')->where('status', '!=', 'cancelled')->orderBy('name')->get()->map(fn ($t) => ['id' => $t->id, 'name' => $t->name,
            'at' => self::iso($last[$t->id] ?? null), 'failed' => isset($bad[$t->id]) && (! isset($last[$t->id]) || $bad[$t->id] > $last[$t->id]),
            'stale' => ! isset($last[$t->id]) || now()->subHours(36)->gt($last[$t->id])])];
    }

    // ---- audit trail ------------------------------------------------------------------------------

    public function audit_(Request $request)
    {
        $names = $this->names();
        $q = trim((string) $request->query('q'));
        $rows = $this->central('platform_audit')->leftJoin('tenants', 'tenants.id', '=', 'platform_audit.tenant_id')
            ->when($request->query('user'), fn ($x, $u) => $x->where('platform_user_id', (int) $u))
            ->when($q !== '', fn ($x) => $x->where(fn ($w) => $w->where('label', 'like', "%$q%")->orWhere('event', 'like', "%$q%")->orWhere('tenants.name', 'like', "%$q%")))
            ->orderByDesc('platform_audit.id')->limit(500)->get(['platform_audit.*', 'tenants.name as tenant_name']);

        return ['data' => $rows->map(fn ($r) => ['event' => $r->event, 'label' => $r->label, 'by' => $names[$r->platform_user_id] ?? '—', 'tenant' => $r->tenant_id ? ['id' => $r->tenant_id, 'name' => $r->tenant_name] : null, 'ip' => $r->ip, 'at' => self::iso($r->created_at)]),
            'team' => collect($names)->map(fn ($n, $id) => ['id' => $id, 'name' => $n])->values()];
    }

    // ---- settings ---------------------------------------------------------------------------------

    public function settings()
    {
        return ['fields' => PlatformSettings::all(), 'payfast' => ['merchant_id' => config('platform.payfast.merchant_id') ? substr((string) config('platform.payfast.merchant_id'), 0, 3).'•••••' : null, 'sandbox' => (bool) config('platform.payfast.sandbox'),
            'ready' => app(\App\Platform\Billing\PayFast::class)->configured()], 'domain' => config('platform.central_domain'), 'mail_from' => config('mail.from.address')];
    }

    public function saveSettings(Request $request)
    {
        $this->allow('settings');
        $rules = [];
        foreach (PlatformSettings::FIELDS as $k => [, $label, $type]) {
            $rules[$k] = match ($type) {
                'email' => ['sometimes', 'nullable', 'email', 'max:190'], 'number' => ['sometimes', 'required', 'integer', 'between:0,365'], 'bool' => ['sometimes', 'boolean'],
                'days' => ['sometimes', 'array', 'max:6'], default => ['sometimes', 'nullable', 'string', 'max:190'],
            };
            if ($type === 'days') {
                $rules[$k.'.*'] = ['integer', 'between:0,60'];
            }
        }
        $d = $request->validate($rules);
        $day = fn ($k) => (int) ($d[$k] ?? config(PlatformSettings::FIELDS[$k][0]));
        if (! ($day('suspend_after_days') < $day('lock_after_days') && $day('lock_after_days') < $day('cancel_after_days'))) {
            throw ValidationException::withMessages(['lock_after_days' => 'The steps must come one after the other: read-only, then locked, then cancelled.']);
        }
        PlatformSettings::save($d);
        $this->audit('settings', 'Settings changed: '.implode(', ', array_map(fn ($k) => strtolower(PlatformSettings::FIELDS[$k][1]), array_keys($d))));

        return $this->settings();
    }
}
