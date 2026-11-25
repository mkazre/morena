<?php

namespace App\Platform\Site;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Something wrong, or planned maintenance, on the status page. */
class Incident extends Model
{
    protected $connection = 'central';

    protected $table = 'site_incidents';

    protected $guarded = ['id'];

    /** kind => its steps; the last one closes it. */
    public const STEPS = [
        'incident' => ['investigating' => 'Investigating', 'identified' => 'Identified', 'monitoring' => 'Monitoring', 'resolved' => 'Resolved'],
        'maintenance' => ['scheduled' => 'Planned', 'in_progress' => 'In progress', 'completed' => 'Completed'],
    ];

    public const IMPACTS = ['minor' => 'Minor', 'major' => 'Major', 'critical' => 'Critical'];

    /** How a part of the platform is doing, best first. */
    public const LEVELS = ['operational' => 'Operational', 'maintenance' => 'Maintenance', 'degraded' => 'Slow or limited', 'partial' => 'Partly down', 'major' => 'Down'];

    protected function casts(): array
    {
        return ['components' => 'array', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'resolved_at' => 'datetime'];
    }

    public static function closes(string $status): bool
    {
        return in_array($status, ['resolved', 'completed'], true);
    }

    public function updates()
    {
        return DB::connection('central')->table('site_incident_updates')->where('incident_id', $this->id)->orderByDesc('created_at')->orderByDesc('id')->get();
    }

    /** @param array<int,string>|null $names our people, for the console only */
    public function out(?array $names = null): array
    {
        $steps = self::STEPS[$this->kind] ?? [];

        return $this->only(['id', 'kind', 'title', 'impact', 'status']) + ['status_label' => $steps[$this->status] ?? $this->status, 'impact_label' => self::IMPACTS[$this->impact] ?? $this->impact,
            'components' => $this->components ?? [], 'starts_at' => $this->starts_at?->toIso8601String(), 'ends_at' => $this->ends_at?->toIso8601String(), 'resolved_at' => $this->resolved_at?->toIso8601String(),
            'updates' => $this->updates()->map(fn ($u) => ['id' => $u->id, 'status' => $u->status, 'label' => $steps[$u->status] ?? $u->status, 'body' => $u->body, 'at' => Carbon::parse($u->created_at)->toIso8601String()]
                + ($names !== null ? ['by' => $names[$u->created_by] ?? null] : []))->values()];
    }
}
