<?php

namespace App\Domain\Work\Actions;

use App\Domain\Work\Services\TaskNotifier;
use App\Models\BoardColumn;
use App\Models\Employee;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskLabel;
use Illuminate\Support\Facades\DB;

class CreateTask
{
    public function __construct(private LogTaskActivity $log, private ManageProject $projects, private TaskNotifier $notify) {}

    public function __invoke(Project $project, array $data, ?string $actorId): Task
    {
        $task = DB::transaction(function () use ($project, $data, $actorId) {
            // Numbers are per project: lock the row so two people adding at once do not get the same one.
            Project::whereKey($project->id)->lockForUpdate()->first();
            $cols = BoardColumn::where('project_id', $project->id)->orderBy('position')->get();
            $column = $cols->firstWhere('id', $data['column_id'] ?? null) ?? $cols->get(1) ?? $cols->first();
            $number = (int) Task::where('project_id', $project->id)->max('number') + 1;
            $task = Task::create([
                'project_id' => $project->id,
                'number' => $number,
                'title' => trim($data['title']),
                'body_md' => $data['body_md'] ?? '',
                'column_id' => $column->id,
                'priority' => $data['priority'] ?? 'medium',
                'assignee_id' => $data['assignee_id'] ?? null,
                'reporter_id' => $actorId,
                'estimate_minutes' => $data['estimate_minutes'] ?? null,
                'due_on' => $data['due_on'] ?? null,
                'position' => Task::where('column_id', $column->id)->count(),
            ]);
            foreach (array_unique($data['label_ids'] ?? []) as $labelId) {
                TaskLabel::create(['task_id' => $task->id, 'label_id' => $labelId]);
            }
            ($this->log)($task->id, $actorId, 'created the task');
            if ($task->assignee_id) {
                $this->projects->ensureMember($project, $task->assignee_id);
                ($this->log)($task->id, $actorId, 'assigned the task to '.(Employee::find($task->assignee_id)?->name ?? $task->assignee_id));
            }

            return $task->setRelation('project', $project);
        });
        $this->notify->assigned($task, $actorId);

        return $task;
    }
}
