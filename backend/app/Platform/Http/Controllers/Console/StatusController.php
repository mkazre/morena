<?php

namespace App\Platform\Http\Controllers\Console;

use App\Platform\Site\Incident;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The public status page: the parts of the platform, incidents and planned maintenance. */
class StatusController extends Base
{
    public function index()
    {
        $names = $this->names();

        return ['components' => $this->central('site_components')->orderBy('sort')->orderBy('id')->get(['id', 'name', 'description', 'status', 'sort']),
            'incidents' => Incident::latest('starts_at')->latest('id')->limit(200)->get()->map(fn ($i) => $i->out($names)),
            'levels' => Incident::LEVELS, 'steps' => Incident::STEPS, 'impacts' => Incident::IMPACTS];
    }

    // ---- parts ----------------------------------------------------------------------------------------

    public function saveComponent(Request $request, ?int $id = null)
    {
        $this->allow('website');
        $row = $this->central('site_components');
        $new = $id === null;
        $d = $request->validate(['name' => [$new ? 'required' : 'sometimes', 'required', 'string', 'max:80'], 'description' => ['sometimes', 'nullable', 'string', 'max:250'], 'status' => ['sometimes', Rule::in(array_keys(Incident::LEVELS))]]);
        if ($new) {
            $row->insert($d + ['sort' => (int) $this->central('site_components')->max('sort') + 1, 'created_at' => now(), 'updated_at' => now()]);
            $this->audit('website', 'Status page: “'.$d['name'].'” added');
        } else {
            $was = $this->central('site_components')->where('id', $id)->first();
            abort_unless($was, 404);
            $row->where('id', $id)->update($d + ['updated_at' => now()]);
            $this->audit('website', 'Status page: “'.($d['name'] ?? $was->name).'” '.(isset($d['status']) && $d['status'] !== $was->status ? 'is now '.strtolower(Incident::LEVELS[$d['status']]) : 'changed'));
        }

        return $this->index();
    }

    public function componentAction(Request $request, int $id)
    {
        $this->allow('website');
        $do = $request->validate(['action' => ['required', Rule::in(['up', 'down'])]])['action'];
        $ids = $this->central('site_components')->orderBy('sort')->orderBy('id')->pluck('id')->all();
        $i = array_search($id, $ids);
        abort_if($i === false, 404);
        $j = $i + ($do === 'up' ? -1 : 1);
        if (isset($ids[$j])) {
            [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
        }
        foreach ($ids as $k => $x) {
            $this->central('site_components')->where('id', $x)->update(['sort' => $k + 1]);
        }

        return $this->index();
    }

    public function deleteComponent(int $id)
    {
        $this->allow('website');
        $c = $this->central('site_components')->where('id', $id)->first();
        abort_unless($c, 404);
        $this->central('site_components')->where('id', $id)->delete();
        $this->audit('website', 'Status page: “'.$c->name.'” removed');

        return $this->index();
    }

    // ---- incidents and maintenance ----------------------------------------------------------------------

    private function components(array $ids, string $level): void
    {
        if ($ids) {
            $this->central('site_components')->whereIn('id', $ids)->update(['status' => $level, 'updated_at' => now()]);
        }
    }

    private function rules(string $kind): array
    {
        return ['title' => ['required', 'string', 'max:160'], 'impact' => ['nullable', Rule::in(array_keys(Incident::IMPACTS))], 'components' => ['nullable', 'array'], 'components.*' => ['integer', Rule::exists('central.site_components', 'id')],
            'starts_at' => [$kind === 'maintenance' ? 'required' : 'nullable', 'date'], 'ends_at' => ['nullable', 'date', 'after:starts_at']];
    }

    private function dates(array $d): array
    {
        foreach (['starts_at', 'ends_at'] as $k) {
            $d[$k] = self::moment($d[$k] ?? null);
        }

        return $d;
    }

    public function store(Request $request)
    {
        $this->allow('website');
        $kind = $request->validate(['kind' => ['required', Rule::in(array_keys(Incident::STEPS))]])['kind'];
        $d = $this->dates($request->validate($this->rules($kind) + ['status' => ['required', Rule::in(array_keys(Incident::STEPS[$kind]))], 'body' => ['required', 'string', 'max:4000'], 'level' => ['nullable', Rule::in(array_keys(Incident::LEVELS))]],
            ['title.required' => 'Say what is happening.', 'body.required' => 'Write the first update.', 'starts_at.required' => 'When does it start?', 'ends_at.after' => 'The end must be after the start.']));
        $ids = array_map('intval', $d['components'] ?? []);
        $i = Incident::create(['kind' => $kind, 'title' => $d['title'], 'impact' => $d['impact'] ?? 'minor', 'status' => $d['status'], 'components' => $ids, 'starts_at' => $d['starts_at'] ?? now(), 'ends_at' => $d['ends_at'],
            'resolved_at' => Incident::closes($d['status']) ? now() : null, 'created_by' => $this->me()->id]);
        $this->addUpdate($i, $d['status'], $d['body']);
        if (! Incident::closes($d['status']) && $d['status'] !== 'scheduled') {
            $this->components($ids, $d['level'] ?? ($kind === 'maintenance' ? 'maintenance' : 'degraded'));
        }
        $this->audit('website', 'Status page: '.($kind === 'maintenance' ? 'maintenance' : 'incident').' “'.$i->title.'” added');

        return $this->index();
    }

    private function addUpdate(Incident $i, string $status, string $body): void
    {
        $this->central('site_incident_updates')->insert(['incident_id' => $i->id, 'status' => $status, 'body' => $body, 'created_by' => $this->me()->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function restore(Incident $i): void
    {
        $busy = Incident::whereNull('resolved_at')->where('status', '!=', 'scheduled')->where('id', '!=', $i->id)->get()->flatMap(fn ($x) => $x->components ?? [])->all();
        $this->components(array_values(array_diff($i->components ?? [], $busy)), 'operational');
    }

    public function update(Request $request, int $id)
    {
        $this->allow('website');
        $i = Incident::findOrFail($id);
        $d = $this->dates($request->validate($this->rules($i->kind)));
        $i->update(['title' => $d['title'], 'impact' => $d['impact'] ?? $i->impact, 'components' => array_map('intval', $d['components'] ?? []), 'starts_at' => $d['starts_at'] ?? $i->starts_at, 'ends_at' => $d['ends_at']]);
        $this->audit('website', 'Status page: “'.$i->title.'” changed');

        return $this->index();
    }

    /** A new update. Closing it puts the parts it touched back to operational (unless something else still affects them). */
    public function post(Request $request, int $id)
    {
        $this->allow('website');
        $i = Incident::findOrFail($id);
        $d = $request->validate(['status' => ['required', Rule::in(array_keys(Incident::STEPS[$i->kind]))], 'body' => ['required', 'string', 'max:4000'], 'level' => ['nullable', Rule::in(array_keys(Incident::LEVELS))]],
            ['body.required' => 'Write what is new.']);
        $this->addUpdate($i, $d['status'], $d['body']);
        $done = Incident::closes($d['status']);
        $i->update(['status' => $d['status'], 'resolved_at' => $done ? ($i->resolved_at ?? now()) : null]);
        $ids = $i->components ?? [];
        if ($done) {
            $this->restore($i);
        } elseif (! empty($d['level'])) {
            $this->components($ids, $d['level']);
        } elseif ($d['status'] === 'in_progress') {
            $this->components($ids, 'maintenance');
        }
        $this->audit('website', 'Status page: “'.$i->title.'” — '.Incident::STEPS[$i->kind][$d['status']]);

        return $this->index();
    }

    public function updateText(Request $request, int $id, int $update)
    {
        $this->allow('website');
        $row = fn () => $this->central('site_incident_updates')->where('incident_id', $id)->where('id', $update);
        abort_unless($row()->exists(), 404);
        if ($request->isMethod('delete')) {
            if ($this->central('site_incident_updates')->where('incident_id', $id)->count() < 2) {
                throw ValidationException::withMessages(['body' => 'This is the only update. Delete the whole entry instead.']);
            }
            $row()->delete();
        } else {
            $row()->update($request->validate(['body' => ['required', 'string', 'max:4000']]) + ['updated_at' => now()]);
        }

        return $this->index();
    }

    public function destroy(int $id)
    {
        $this->allow('website');
        $i = Incident::findOrFail($id);
        if (! $i->resolved_at && $i->status !== 'scheduled') {
            $this->restore($i);
        }
        $i->delete();
        $this->audit('website', 'Status page: “'.$i->title.'” deleted');

        return $this->index();
    }
}
