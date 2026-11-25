<?php

namespace App\Platform\Http\Controllers\Console;

use App\Platform\Mail\PlatformMessage;
use App\Platform\Site\Application;
use App\Platform\Site\Html;
use App\Platform\Site\Job;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Vacancies on the careers page, and the people who applied. */
class CareersController extends Base
{
    private function job(Job $j): array
    {
        return $j->only(['id', 'title', 'slug', 'location', 'department', 'type', 'pay', 'summary', 'sort', 'views']) + ['state' => $j->state(), 'closes_on' => $j->closes_on?->toDateString(), 'path' => '/careers/'.$j->slug,
            'applications' => $j->applications_count ?? $j->applications()->count(), 'new' => $j->new_count ?? 0, 'updated_at' => self::iso($j->updated_at)];
    }

    public function index()
    {
        return ['jobs' => Job::withCount(['applications', 'applications as new_count' => fn ($q) => $q->where('stage', 'new')])->orderBy('sort')->orderBy('id')->get()->map(fn ($j) => $this->job($j)),
            'types' => Job::TYPES, 'stages' => Application::STAGES, 'new' => Application::where('stage', 'new')->count()];
    }

    public function show(int $id)
    {
        $j = Job::withCount('applications')->findOrFail($id);

        return ['job' => $this->job($j) + ['body' => $j->body, 'status' => $j->status], 'types' => Job::TYPES];
    }

    public function save(Request $request, ?int $id = null)
    {
        $this->allow('website');
        $j = $id ? Job::findOrFail($id) : new Job(['created_by' => $this->me()->id, 'sort' => (int) Job::max('sort') + 1]);
        $d = $request->validate(['title' => ['required', 'string', 'max:160'], 'slug' => ['nullable', 'string', 'max:160'], 'location' => ['nullable', 'string', 'max:120'], 'department' => ['nullable', 'string', 'max:80'],
            'type' => ['nullable', Rule::in(Job::TYPES)], 'pay' => ['nullable', 'string', 'max:120'], 'summary' => ['nullable', 'string', 'max:300'], 'body' => ['nullable', 'string', 'max:200000'],
            'status' => ['required', Rule::in(['draft', 'open', 'closed'])], 'closes_on' => ['nullable', 'date']], ['title.required' => 'Give the job a title.']);
        $d['body'] = Html::clean($d['body'] ?? '');
        if ($d['status'] === 'open' && $d['body'] === '') {
            throw ValidationException::withMessages(['body' => 'Describe the job before opening it.']);
        }
        if ($d['status'] === 'open' && ! empty($d['closes_on']) && Carbon::parse($d['closes_on'])->lt(now()->startOfDay())) {
            throw ValidationException::withMessages(['closes_on' => 'This date has passed.']);
        }
        $d['slug'] = WebsiteController::slug($d['slug'] ?? null ?: $d['title'], Job::query(), $j);
        $j->fill($d)->save();
        $this->audit('website', 'Careers: “'.$j->title.'” '.($id ? 'changed' : 'added').' ('.$j->state().')');

        return $this->show($j->id);
    }

    public function action(Request $request, int $id)
    {
        $this->allow('website');
        $j = Job::findOrFail($id);
        $do = $request->validate(['action' => ['required', Rule::in(['open', 'close', 'duplicate', 'up', 'down'])]])['action'];
        if ($do === 'open') {
            abort_if((string) $j->body === '', 422, 'It has no description yet. Open it and write one first.');
            $j->update(['status' => 'open', 'closes_on' => $j->closes_on && $j->closes_on->lt(now()->startOfDay()) ? null : $j->closes_on]);
        } elseif ($do === 'close') {
            $j->update(['status' => 'closed']);
        } elseif ($do === 'duplicate') {
            $n = $j->replicate(['views']);
            $n->fill(['title' => mb_substr($j->title, 0, 150).' (copy)', 'status' => 'draft', 'closes_on' => null, 'created_by' => $this->me()->id, 'sort' => (int) Job::max('sort') + 1]);
            $n->slug = WebsiteController::slug($n->title, Job::query(), $n);
            $n->save();

            return $this->index() + ['id' => $n->id];
        } else {
            WebsiteController::move(Job::orderBy('sort')->orderBy('id')->get(), $j->id, $do);

            return $this->index();
        }
        $this->audit('website', 'Careers: “'.$j->title.'” '.($do === 'open' ? 'opened' : 'closed'));

        return $this->index();
    }

    /** The vacancy goes; the people who applied stay under Applications. */
    public function destroy(int $id)
    {
        $this->allow('website');
        $j = Job::findOrFail($id);
        $j->delete();
        $this->audit('website', 'Careers: “'.$j->title.'” deleted');

        return $this->index();
    }

    // ---- applications (personal information: only people who may handle them) ----------------------------

    private function application(Application $a): array
    {
        return $a->only(['id', 'job_id', 'job_title', 'name', 'email', 'phone', 'link', 'message', 'stage']) + ['cv' => $a->cv_path ? ($a->cv_name ?: 'CV') : null, 'at' => self::iso($a->created_at),
            'kept_until' => $a->stage === 'hired' ? null : self::iso($a->updated_at->copy()->addMonths(Application::KEEP_MONTHS))];
    }

    public function applications()
    {
        $this->allow('applicants');

        return ['data' => Application::latest('id')->limit(2000)->get()->map(fn ($a) => $this->application($a)), 'stages' => Application::STAGES, 'jobs' => Job::orderBy('sort')->get(['id', 'title'])];
    }

    public function applicationShow(int $id)
    {
        $this->allow('applicants');
        $a = Application::findOrFail($id);
        $names = $this->names();

        return ['application' => $this->application($a), 'stages' => Application::STAGES,
            'notes' => $this->central('site_application_notes')->where('application_id', $id)->latest('id')->get()->map(fn ($n) => ['id' => $n->id, 'kind' => $n->kind, 'body' => $n->body, 'by' => $names[$n->platform_user_id] ?? '—', 'at' => self::iso($n->created_at)])];
    }

    private function note(int $id, string $kind, string $body): void
    {
        $this->central('site_application_notes')->insert(['application_id' => $id, 'platform_user_id' => $this->me()->id, 'kind' => $kind, 'body' => $body, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Move to a stage, add a note, or email the applicant. */
    public function applicationUpdate(Request $request, int $id)
    {
        $this->allow('applicants');
        $a = Application::findOrFail($id);
        $d = $request->validate(['stage' => ['sometimes', Rule::in(array_keys(Application::STAGES))], 'note' => ['sometimes', 'required', 'string', 'max:4000'],
            'subject' => ['sometimes', 'required', 'string', 'max:150'], 'email' => ['required_with:subject', 'string', 'max:6000']]);
        if (isset($d['stage']) && $d['stage'] !== $a->stage) {
            $a->update(['stage' => $d['stage']]);
            $this->note($id, 'system', 'Moved to '.Application::STAGES[$d['stage']]);
        }
        if (isset($d['note'])) {
            $this->note($id, 'note', $d['note']);
        }
        if (isset($d['subject'])) {
            try {
                Mail::to($a->email)->send(new PlatformMessage($d['subject'], $d['subject'], array_values(array_filter(array_map('trim', preg_split('/\R+/', $d['email']))))));
            } catch (Throwable $e) {
                report($e);
                abort(422, 'The email could not be sent. Check the mail settings and try again.');
            }
            $this->note($id, 'email', $d['subject']."\n\n".$d['email']);
        }

        return $this->applicationShow($id);
    }

    public function applicationDelete(int $id)
    {
        $this->allow('applicants');
        $a = Application::findOrFail($id);
        $a->delete();
        $this->audit('website', 'Careers: an application for “'.$a->job_title.'” was deleted');

        return ['ok' => true];
    }

    public function cv(int $id, \App\Services\FileStore $files)
    {
        $this->allow('applicants');
        $a = Application::findOrFail($id);
        abort_unless($a->cv_path, 404);
        $this->audit('website', 'Careers: CV opened for “'.$a->job_title.'”');

        return tap($files->download($a->cv_path, $a->cv_name ?: 'CV'), fn ($r) => $r->headers->set('X-Content-Type-Options', 'nosniff'));
    }
}
