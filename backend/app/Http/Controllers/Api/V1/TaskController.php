<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Deal;
use App\Models\Lead;
use App\Models\Listing;
use App\Models\Task;
use App\Models\User;
use App\Services\Notifier;
use App\Support\Scope;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Tasks & follow-ups, optionally linked to a lead, deal or listing.
 *
 * Own tasks are simply ticked off. A task given to someone else follows a review loop:
 * open → the assignee replies with what they did ("submitted") → the giver closes it, or sends it back (open).
 */
class TaskController extends Controller
{
    public const RELATED = ['lead' => Lead::class, 'deal' => Deal::class, 'listing' => Listing::class];

    public function __construct(private Notifier $notifier) {}

    /** GET /tasks?scope=mine|given|team&status=open|submitted|closed|done */
    public function index(Request $request)
    {
        $user = $request->user();
        $scope = $request->input('scope', 'mine');
        // Everyone on a deal sees all of its tasks (the deal page lists them), not just their own.
        $dealView = $request->input('related_type') === 'deal' && DealController::scoped($request)->whereKey($request->integer('related_id'))->exists();
        $q = Task::with(['assignee', 'creator', 'related', 'updates.user'])
            ->when(! $dealView && $scope === 'given', fn ($q) => $q->where('created_by', $user->id)->where('assigned_to', '!=', $user->id))
            ->when(! $dealView && ($scope === 'mine' || ($scope === 'team' && ! $this->canSeeOthers($user))), fn ($q) => $q->where('assigned_to', $user->id))
            ->when($user->hasRole('branch_manager') && $scope === 'team', fn ($q) => $q->whereHas('assignee', fn ($a) => $a->where('branch_id', $user->branch_id)))
            ->when($request->filled('related_type'), fn ($q) => $q->where('related_type', self::RELATED[$request->input('related_type')] ?? '')->where('related_id', $request->integer('related_id')))
            ->when(in_array($request->input('status'), ['open', 'submitted', 'closed'], true), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->input('status') === 'done', fn ($q) => $q->where('status', 'closed'))
            ->orderByRaw("case status when 'submitted' then 0 when 'open' then 1 else 2 end")
            ->orderByRaw('due_at is null')->orderBy('due_at')->latest('completed_at')->limit(300);

        $rows = $q->get();

        return ['data' => $rows->map(fn ($t) => $this->present($t, $user)),
            'counts' => [
                'awaiting_my_review' => Task::where('created_by', $user->id)->where('assigned_to', '!=', $user->id)->where('status', 'submitted')->count(),
                'given_open' => Task::where('created_by', $user->id)->where('assigned_to', '!=', $user->id)->where('status', 'open')->count(),
            ]];
    }

    /** GET /tasks/{id} — one task with its thread (mobile task screen). */
    public function show(Request $request, Task $task)
    {
        $this->authorizeTask($request->user(), $task);

        return $this->present($task->load(['assignee', 'creator', 'related', 'updates.user']), $request->user());
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $user = $request->user();
        $data['assigned_to'] = $this->canSeeOthers($user) ? ($data['assigned_to'] ?? $user->id) : $user->id;
        $task = Task::create($data + ['created_by' => $user->id, 'status' => 'open']);
        if ($task->assigned_to !== $user->id) {
            $this->notifier->send($task->assigned_to, 'task', 'New task from '.$user->name, $task->title.($task->due_at ? ' · due '.$task->due_at->format('j M H:i') : ''), '/work/Tasks.html');
        }

        return $this->present($task->load(['assignee', 'creator', 'related', 'updates.user']), $user);
    }

    public function update(Request $request, Task $task)
    {
        $user = $request->user();
        $this->authorizeTask($user, $task);
        $data = $this->validated($request, true);
        // Only whoever gave the task (or a manager) can change what was asked or who does it.
        if (! $this->canSeeOthers($user) || ($task->isDelegated() && $task->assigned_to === $user->id && $task->created_by !== $user->id)) {
            unset($data['assigned_to']);
            if ($task->isDelegated() && $task->created_by !== $user->id) {
                $data = collect($data)->only(['notes'])->all();
            }
        }
        $before = $task->assigned_to;
        $task->update($data);
        if ($task->assigned_to !== $before && $task->assigned_to !== $user->id) {
            $this->notifier->send($task->assigned_to, 'task', 'Task passed to you by '.$user->name, $task->title, '/work/Tasks.html');
        }

        return $this->present($task->fresh(['assignee', 'creator', 'related', 'updates.user']), $user);
    }

    /** Tick box: own task → done / not done. Given task → assignee submits, giver closes, closed → reopen. */
    public function toggle(Request $request, Task $task)
    {
        $user = $request->user();
        $this->authorizeTask($user, $task);
        if (! $task->isDelegated()) {
            $closing = $task->status !== 'closed';
            $task->update(['status' => $closing ? 'closed' : 'open', 'completed_at' => $closing ? now() : null, 'closed_by' => $closing ? $user->id : null]);
            if ($closing && $task->related instanceof Lead) {
                $task->related->update(['last_contacted_at' => now()]); // finishing a lead follow-up counts as contact
            }

            return $this->present($task->fresh(['assignee', 'creator', 'related', 'updates.user']), $user);
        }
        if ($task->status === 'closed') {
            return $this->reopen($request, $task);
        }
        if ($this->isReviewer($user, $task)) {
            return $this->close($request, $task);
        }

        return $this->respond($request, $task);
    }

    /** POST /tasks/{id}/respond {body} — the assignee reports what was done and hands it back for review. */
    public function respond(Request $request, Task $task)
    {
        $user = $request->user();
        $this->authorizeTask($user, $task);
        abort_unless($task->assigned_to === $user->id, 403, 'Only the person the task was given to can submit it.');
        abort_if($task->status === 'closed', 422, 'This task is already closed.');
        $body = $request->validate(['body' => ['nullable', 'string', 'max:4000']])['body'] ?? null;
        if (! $task->isDelegated()) {
            return $this->toggle($request, $task);
        }
        $task->update(['status' => 'submitted', 'submitted_at' => now()]);
        $task->updates()->create(['user_id' => $user->id, 'kind' => 'submitted', 'body' => $body, 'created_at' => now()]);
        if ($task->related instanceof Lead) {
            $task->related->update(['last_contacted_at' => now()]);
        }
        $this->notifier->send($task->created_by, 'task', $user->name.' finished: '.$task->title, $body ? mb_substr($body, 0, 140) : 'Waiting for you to review and close it.', '/work/Tasks.html?scope=given');

        return $this->present($task->fresh(['assignee', 'creator', 'related', 'updates.user']), $user);
    }

    /** POST /tasks/{id}/updates {body} — a progress note on the thread (either side), without changing status. */
    public function comment(Request $request, Task $task)
    {
        $user = $request->user();
        $this->authorizeTask($user, $task);
        $body = $request->validate(['body' => ['required', 'string', 'max:4000']])['body'];
        $task->updates()->create(['user_id' => $user->id, 'kind' => 'comment', 'body' => $body, 'created_at' => now()]);
        $other = $user->id === $task->assigned_to ? $task->created_by : $task->assigned_to;
        if ($other && $other !== $user->id) {
            $this->notifier->send($other, 'task', $user->name.' updated: '.$task->title, mb_substr($body, 0, 140), '/work/Tasks.html'.($other === $task->created_by ? '?scope=given' : ''));
        }

        return $this->present($task->fresh(['assignee', 'creator', 'related', 'updates.user']), $user);
    }

    /** POST /tasks/{id}/close {body?} — the giver is happy: closed with today's date. */
    public function close(Request $request, Task $task)
    {
        $user = $request->user();
        $this->authorizeTask($user, $task);
        abort_unless($this->isReviewer($user, $task) || ! $task->isDelegated(), 403, 'Only the person who gave the task can close it.');
        $body = $request->validate(['body' => ['nullable', 'string', 'max:4000']])['body'] ?? null;
        $task->update(['status' => 'closed', 'completed_at' => now(), 'closed_by' => $user->id]);
        $task->updates()->create(['user_id' => $user->id, 'kind' => 'closed', 'body' => $body, 'created_at' => now()]);
        if ($task->assigned_to !== $user->id) {
            $this->notifier->send($task->assigned_to, 'task', 'Task closed by '.$user->name, $task->title.($body ? ' — '.mb_substr($body, 0, 100) : ''), '/work/Tasks.html');
        }

        return $this->present($task->fresh(['assignee', 'creator', 'related', 'updates.user']), $user);
    }

    /** POST /tasks/{id}/send-back {body} — not done yet; goes back to the assignee with what's missing. */
    public function sendBack(Request $request, Task $task)
    {
        $user = $request->user();
        $this->authorizeTask($user, $task);
        abort_unless($task->isDelegated() && $this->isReviewer($user, $task), 403, 'Only the person who gave the task can send it back.');
        $body = $request->validate(['body' => ['required', 'string', 'max:4000']])['body'];
        $task->update(['status' => 'open', 'submitted_at' => null, 'completed_at' => null, 'closed_by' => null]);
        $task->updates()->create(['user_id' => $user->id, 'kind' => 'sent_back', 'body' => $body, 'created_at' => now()]);
        $this->notifier->send($task->assigned_to, 'task', 'Task sent back by '.$user->name, $task->title.' — '.mb_substr($body, 0, 120), '/work/Tasks.html');

        return $this->present($task->fresh(['assignee', 'creator', 'related', 'updates.user']), $user);
    }

    public function reopen(Request $request, Task $task)
    {
        $user = $request->user();
        $this->authorizeTask($user, $task);
        abort_if($task->isDelegated() && ! $this->isReviewer($user, $task), 403, 'Only the person who gave the task can reopen it.');
        $task->update(['status' => 'open', 'completed_at' => null, 'submitted_at' => null, 'closed_by' => null]);
        if ($task->isDelegated()) {
            $task->updates()->create(['user_id' => $user->id, 'kind' => 'reopened', 'created_at' => now()]);
            $this->notifier->send($task->assigned_to, 'task', 'Task reopened by '.$user->name, $task->title, '/work/Tasks.html');
        }

        return $this->present($task->fresh(['assignee', 'creator', 'related', 'updates.user']), $user);
    }

    public function destroy(Request $request, Task $task)
    {
        $user = $request->user();
        $this->authorizeTask($user, $task);
        abort_if($task->isDelegated() && $task->created_by !== $user->id && ! Scope::isOrgWide($user), 403, 'Only the person who gave the task can delete it.');
        $task->delete();

        return response()->noContent();
    }

    private function canSeeOthers(User $u): bool
    {
        return $u->hasAnyRole(['admin', 'branch_manager', 'hr']);
    }

    /** The giver reviews; admins can step in too. */
    private function isReviewer(User $u, Task $t): bool
    {
        return $t->created_by === $u->id || ($u->hasRole('admin') && $t->assigned_to !== $u->id);
    }

    private function authorizeTask(User $u, Task $t): void
    {
        abort_unless($t->assigned_to === $u->id || $t->created_by === $u->id || Scope::isOrgWide($u)
            || ($u->hasRole('branch_manager') && $t->assignee?->branch_id === $u->branch_id), 404);
    }

    private function validated(Request $request, bool $partial = false): array
    {
        $data = $request->validate([
            'title' => [$partial ? 'sometimes' : 'required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'due_at' => ['nullable', 'date'],
            'priority' => ['sometimes', Rule::in(['low', 'normal', 'high'])],
            'assigned_to' => ['nullable', 'exists:users,id'],
            'related_type' => ['nullable', Rule::in(array_keys(self::RELATED))],
            'related_id' => ['nullable', 'required_with:related_type', 'integer'],
        ]);
        if (array_key_exists('related_type', $data)) {
            $data['related_type'] = $data['related_type'] ? self::RELATED[$data['related_type']] : null;
        }

        return $data;
    }

    public static function relatedLink(?object $m): ?array
    {
        return match (true) {
            $m instanceof Lead => ['type' => 'lead', 'label' => 'Lead: '.$m->name, 'url' => '/sales/Leads.html?search='.urlencode($m->name)],
            $m instanceof Deal => ['type' => 'deal', 'label' => 'Deal: '.$m->property_title, 'url' => '/sales/DealDetail.html?id='.$m->id],
            $m instanceof Listing => ['type' => 'listing', 'label' => 'Listing: '.$m->title, 'url' => '/sales/Brochure.html?id='.$m->id],
            default => null,
        };
    }

    private function present(Task $t, ?User $viewer = null): array
    {
        $delegated = $t->isDelegated();
        $viewer ??= request()->user();

        return [
            'id' => $t->id, 'title' => $t->title, 'notes' => $t->notes, 'priority' => $t->priority,
            'status' => $t->status, 'delegated' => $delegated,
            'due_at' => $t->due_at?->toIso8601String(), 'done' => $t->status === 'closed', 'completed_at' => $t->completed_at?->toIso8601String(),
            'submitted_at' => $t->submitted_at?->toIso8601String(), 'created_at' => $t->created_at?->toIso8601String(),
            'overdue' => $t->status === 'open' && $t->due_at && $t->due_at->isPast(),
            'assigned_to' => $t->assigned_to, 'assignee' => $t->assignee?->name,
            'created_by' => $t->created_by, 'given_by' => $delegated ? $t->creator?->name : null,
            'related' => self::relatedLink($t->related),
            'updates' => $t->relationLoaded('updates') ? $t->updates->map(fn ($u) => ['kind' => $u->kind, 'body' => $u->body, 'by' => $u->user?->name, 'at' => $u->created_at?->toIso8601String()])->values() : [],
            // What the viewer can do next.
            'can_submit' => $viewer && $delegated && $t->assigned_to === $viewer->id && $t->status === 'open',
            'can_review' => $viewer && $delegated && $this->isReviewer($viewer, $t) && $t->status !== 'closed',
            'can_reopen' => $viewer && $t->status === 'closed' && (! $delegated || $this->isReviewer($viewer, $t)),
            'can_edit' => $viewer && (! $delegated || $this->isReviewer($viewer, $t)),
        ];
    }
}
