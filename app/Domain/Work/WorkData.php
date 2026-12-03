<?php

namespace App\Domain\Work;

use App\Domain\Work\Actions\DeleteTask;
use App\Http\Resources\AttachmentResource;
use App\Http\Resources\BoardColumnResource;
use App\Http\Resources\Fmt;
use App\Http\Resources\LabelResource;
use App\Http\Resources\ProjectResource;
use App\Http\Resources\SubtaskResource;
use App\Http\Resources\TaskActivityResource;
use App\Http\Resources\TaskCommentResource;
use App\Http\Resources\TaskResource;
use App\Http\Resources\TaskTimeEntryResource;
use App\Models\Attachment;
use App\Models\BoardColumn;
use App\Models\Client;
use App\Models\Employee;
use App\Models\Label;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Subtask;
use App\Models\Task;
use App\Models\TaskActivity;
use App\Models\TaskComment;
use App\Models\TaskLabel;
use App\Models\TaskTimeEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Builds the Inertia props of the Work pages. Shapes follow resources/js/types/index.ts. */
final class WorkData
{
    private const EMPLOYED = ['active', 'probation', 'on_leave'];

    /** Projects the viewer may open: view_company holders all, others members and leads. */
    public static function visibleProjects(User $user): Builder
    {
        $q = Project::query()->orderBy('name');
        if ($user->checkPermissionTo('view_company')) {
            return $q;
        }

        return $q->where(function ($w) use ($user) {
            $w->where('lead_employee_id', $user->employee_id)
                ->orWhereIn('id', ProjectMember::where('employee_id', $user->employee_id)->select('project_id'));
        });
    }

    /** @param Collection<int, string|null> $ids  @return list<array{id:string,name:string}> */
    public static function people(Collection $ids): array
    {
        return Employee::whereIn('id', $ids->filter()->unique()->values())->orderBy('name')->get(['id', 'name'])
            ->map(fn ($e) => ['id' => $e->id, 'name' => $e->name])->all();
    }

    /** Everyone who can be given a task: people still employed. @return list<array{id:string,name:string}> */
    public static function assignable(): array
    {
        return self::people(Employee::whereIn('status', self::EMPLOYED)->pluck('id'));
    }

    /** SQL for the length of time entries, running timers counted up to now. @return array{0: string, 1: list<string>} */
    private static function secondsSql(): array
    {
        return ['SUM(CASE WHEN ended_at IS NULL THEN GREATEST(0, TIMESTAMPDIFF(SECOND, started_at, ?)) ELSE seconds END)', [now()->toDateTimeString()]];
    }

    /** Task rows for boards and lists: TS Task plus label ids and subtask counts. @return list<array<string,mixed>> */
    public static function taskRows(Collection $tasks): array
    {
        $ids = $tasks->pluck('id');
        $labels = TaskLabel::whereIn('task_id', $ids)->get()->groupBy('task_id');
        $subs = Subtask::whereIn('task_id', $ids)->get()->groupBy('task_id');

        $comments = TaskComment::whereIn('task_id', $ids)->selectRaw('task_id, count(*) as n')->groupBy('task_id')->pluck('n', 'task_id');
        [$sql, $now] = self::secondsSql();
        $tracked = TaskTimeEntry::whereIn('task_id', $ids)->selectRaw("task_id, {$sql} as n", $now)->groupBy('task_id')->pluck('n', 'task_id');

        return $tasks->map(fn (Task $t) => [
            ...TaskResource::make($t)->resolve(),
            'label_ids' => ($labels[$t->id] ?? collect())->pluck('label_id')->values()->all(),
            'subtask_total' => ($subs[$t->id] ?? collect())->count(),
            'subtask_done' => ($subs[$t->id] ?? collect())->where('done', true)->count(),
            'comment_count' => (int) ($comments[$t->id] ?? 0),
            'tracked_seconds' => (int) ($tracked[$t->id] ?? 0),
        ])->values()->all();
    }

    public static function projectRow(Project $p): array
    {
        return [...ProjectResource::make($p)->resolve(), 'client_name' => $p->client?->name];
    }

    /** Full task for the drawer. */
    public static function drawer(Task $task, User $user): array
    {
        $task->loadMissing('project');
        $commentIds = TaskComment::where('task_id', $task->id)->pluck('id');
        $attachments = Attachment::where(fn ($q) => $q->where('attachable_type', 'task')->where('attachable_id', $task->id))
            ->orWhere(fn ($q) => $q->where('attachable_type', 'task_comment')->whereIn('attachable_id', $commentIds))
            ->orderBy('created_at')->get();

        $comments = TaskComment::where('task_id', $task->id)->orderBy('created_at')->get();
        $activity = TaskActivity::where('task_id', $task->id)->orderByDesc('at')->get();
        $memberIds = ProjectMember::where('project_id', $task->project_id)->pluck('employee_id');
        $project = $task->project;
        $now = now();
        $length = fn (TaskTimeEntry $e) => $e->ended_at ? $e->seconds : max(0, (int) ($now->getTimestamp() - $e->started_at->getTimestamp()));
        $entries = TaskTimeEntry::where('task_id', $task->id)->orderByDesc('started_at')->orderByDesc('created_at')->get()
            ->each(fn ($e) => $e->setRelation('task', $task));
        $comments->each(fn ($c) => $c->setRelation('task', $task));
        $canEdit = $user->can('update', $task);
        $mayDelete = $user->can('delete', $task);
        $open = $user->employee_id ? $entries->first(fn ($e) => $e->employee_id === $user->employee_id && ! $e->ended_at) : null;
        $current = $user->employee?->current_task_id;

        return [
            ...self::taskRows(collect([$task]))[0],
            'project' => ['id' => $project->id, 'key' => $project->key, 'name' => $project->name],
            'columns' => BoardColumnResource::collection(BoardColumn::where('project_id', $task->project_id)->orderBy('position')->get())->resolve(),
            'labels' => LabelResource::collection(Label::where(fn ($q) => $q->whereNull('project_id')->orWhere('project_id', $task->project_id))->orderBy('name')->get())->resolve(),
            'member_ids' => $memberIds->values()->all(),
            'assignees' => $canEdit ? self::assignable() : [],
            'people' => self::people($memberIds->merge([$task->assignee_id, $task->reporter_id])
                ->merge($comments->pluck('author_id'))->merge($activity->pluck('actor_id'))->merge($entries->pluck('employee_id'))),
            'can_edit' => $canEdit,
            'can_delete' => $mayDelete && $entries->isEmpty(),
            'delete_blocked' => $mayDelete && $entries->isNotEmpty() ? DeleteTask::BLOCKED : null,
            'subtasks' => SubtaskResource::collection(Subtask::where('task_id', $task->id)->orderBy('position')->get())->resolve(),
            'comments' => $comments->map(fn ($c) => [...TaskCommentResource::make($c)->resolve(), 'can_edit' => $user->can('update', $c), 'can_delete' => $user->can('delete', $c)])->all(),
            'attachments' => $attachments->map(fn ($a) => [...AttachmentResource::make($a)->resolve(), 'path' => route('work.attachments.download', $a)])->values()->all(),
            'activity' => TaskActivityResource::collection($activity)->resolve(),
            'tracked_seconds' => (int) $entries->sum($length),
            'time_entries' => $entries->map(fn ($e) => [...TaskTimeEntryResource::make($e)->resolve(), 'seconds' => $length($e),
                'can_edit' => $user->can('update', $e), 'can_delete' => $user->can('delete', $e)])->values()->all(),
            'time_by_person' => $entries->groupBy('employee_id')->map(fn ($g, $id) => ['employee_id' => $id, 'seconds' => (int) $g->sum($length)])
                ->sortByDesc('seconds')->values()->all(),
            'timer' => [
                'can_track' => $canEdit && $user->employee_id !== null,
                'is_current' => $current === $task->id,
                'running' => $open !== null,
                'running_seconds' => $open ? $length($open) : 0,
                'other_task_key' => $current && $current !== $task->id ? Task::with('project')->find($current)?->key : null,
            ],
        ];
    }

    /** `PULSE-12` -> task of a project the viewer can open. */
    public static function taskByKey(?string $key, User $user, ?Project $within = null): ?Task
    {
        if (! $key || ! preg_match('/^([A-Z][A-Z0-9]{1,9})-(\d+)$/', $key, $m)) {
            return null;
        }
        $project = $within ?? self::visibleProjects($user)->where('key', $m[1])->first();
        if (! $project || $project->key !== $m[1]) {
            return null;
        }

        return Task::where('project_id', $project->id)->where('number', (int) $m[2])->first();
    }

    /** Shared by the board and list pages (closures, so partial reloads stay cheap). @return array<string,mixed> */
    public static function projectScreen(Project $project, User $user, ?string $taskKey): array
    {
        $manage = $user->can('manage', $project);
        $tasks = fn () => Task::with('project')->where('project_id', $project->id)->orderBy('position')->orderBy('number')->get();
        $memberIds = fn () => ProjectMember::where('project_id', $project->id)->pluck('employee_id');

        return [
            'project' => fn () => self::projectRow($project->loadMissing('client')),
            'columns' => fn () => BoardColumnResource::collection(BoardColumn::where('project_id', $project->id)->orderBy('position')->get())->resolve(),
            'tasks' => fn () => self::taskRows($tasks()),
            'members' => fn () => ProjectMember::where('project_id', $project->id)->get()
                ->map(fn ($m) => ['project_id' => $m->project_id, 'employee_id' => $m->employee_id, 'role' => $m->role])->values()->all(),
            'assignees' => fn () => self::assignable(),
            'clients' => fn () => $manage ? self::clients() : [],
            'labels' => fn () => LabelResource::collection(Label::where(fn ($q) => $q->whereNull('project_id')->orWhere('project_id', $project->id))->orderBy('name')->get())->resolve(),
            'people' => fn () => self::people($memberIds()->merge($tasks()->flatMap(fn ($t) => [$t->assignee_id, $t->reporter_id]))
                ->merge(TaskComment::whereIn('task_id', Task::where('project_id', $project->id)->select('id'))->pluck('author_id'))
                ->merge(TaskActivity::whereIn('task_id', Task::where('project_id', $project->id)->select('id'))->pluck('actor_id'))
                ->push($project->lead_employee_id)),
            'candidates' => fn () => $manage ? self::people(Employee::whereIn('status', self::EMPLOYED)
                ->whereNotIn('id', $memberIds())->pluck('id')) : [],
            'can_write' => fn () => $user->can('write', $project),
            'can_manage' => fn () => $manage,
            'task_key' => $taskKey,
            'task' => fn () => ($t = self::taskByKey($taskKey, $user, $project)) ? self::drawer($t, $user) : null,
        ];
    }

    /** Numbers of the overview page. @return array<string, mixed> */
    public static function overview(Project $project): array
    {
        $columns = BoardColumn::where('project_id', $project->id)->orderBy('position')->get();
        $done = $columns->where('is_done', true)->pluck('id')->all();
        $tasks = Task::where('project_id', $project->id)->get(['id', 'column_id', 'assignee_id', 'estimate_minutes', 'due_on']);
        $isDone = fn (Task $t) => in_array($t->column_id, $done, true);
        $today = now()->toDateString();
        $isLate = fn (Task $t) => ! $isDone($t) && $t->due_on && $t->due_on->toDateString() < $today;

        [$sql, $now] = self::secondsSql();
        $tracked = TaskTimeEntry::whereIn('task_id', Task::where('project_id', $project->id)->select('id'))
            ->selectRaw("employee_id, {$sql} as n", $now)->groupBy('employee_id')->pluck('n', 'employee_id');
        $byAssignee = $tasks->groupBy(fn ($t) => $t->assignee_id ?? '');
        $people = ProjectMember::where('project_id', $project->id)->pluck('employee_id')
            ->merge($byAssignee->keys())->merge($tracked->keys())->unique()
            ->map(function ($id) use ($byAssignee, $tracked, $isDone, $isLate) {
                $own = $byAssignee[$id] ?? collect();

                return [
                    'employee_id' => $id === '' ? null : $id,
                    'open' => $own->reject($isDone)->count(),
                    'done' => $own->filter($isDone)->count(),
                    'overdue' => $own->filter($isLate)->count(),
                    'estimate_minutes' => (int) $own->sum('estimate_minutes'),
                    'tracked_seconds' => (int) ($tracked[$id] ?? 0),
                ];
            })->sortBy([['open', 'desc'], ['tracked_seconds', 'desc']])->values()->all();

        return [
            'total' => $tasks->count(),
            'open' => $tasks->reject($isDone)->count(),
            'done' => $tasks->filter($isDone)->count(),
            'overdue' => $tasks->filter($isLate)->count(),
            'unassigned' => $tasks->reject($isDone)->whereNull('assignee_id')->count(),
            'estimate_minutes' => (int) $tasks->sum('estimate_minutes'),
            'tracked_seconds' => (int) $tracked->sum(),
            'by_status' => $columns->map(fn ($c) => ['column_id' => $c->id, 'count' => $tasks->where('column_id', $c->id)->count()])->values()->all(),
            'by_person' => $people,
            'recent' => TaskActivity::with('task')->whereIn('task_id', Task::where('project_id', $project->id)->select('id'))
                ->orderByDesc('at')->orderByDesc('id')->limit(15)->get()
                ->map(fn ($a) => ['id' => $a->id, 'task_key' => "{$project->key}-{$a->task->number}", 'task_title' => $a->task->title,
                    'actor_id' => $a->actor_id, 'text' => $a->text, 'at' => Fmt::dt($a->at)])->all(),
        ];
    }

    /** @return list<array{id:string,name:string}> */
    public static function clients(): array
    {
        return Client::orderBy('name')->get(['id', 'name'])->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->all();
    }
}
