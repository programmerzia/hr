<?php

namespace App\Domain\Work\Services;

use App\Domain\Work\Support\WorkNotification;
use App\Models\Employee;
use App\Models\Task;
use App\Models\TaskComment;
use App\Models\User;
use Illuminate\Support\Str;

/** Inbox messages about tasks. Nobody is told about their own action. */
class TaskNotifier
{
    public function assigned(Task $task, ?string $actorId): void
    {
        if ($task->assignee_id) {
            $this->send([$task->assignee_id], $actorId, $task, "{$this->name($actorId)} assigned {$task->key} to you", $task->title);
        }
    }

    /** The assignee, the reporter and everyone who commented before. */
    public function commented(Task $task, TaskComment $comment): void
    {
        $ids = TaskComment::where('task_id', $task->id)->whereNotNull('author_id')->distinct()->pluck('author_id')
            ->push($task->assignee_id, $task->reporter_id)->all();
        $this->send($ids, $comment->author_id, $task, "{$this->name($comment->author_id)} commented on {$task->key}",
            $comment->body !== '' ? Str::limit($comment->body, 140) : $task->title);
    }

    /** Only people who can still open the project hear about it. @param list<string|null> $employeeIds */
    private function send(array $employeeIds, ?string $actorId, Task $task, string $title, string $body): void
    {
        $ids = collect($employeeIds)->filter()->unique()->reject(fn ($id) => $id === $actorId);
        $link = route('work.board', $task->project, false).'?task='.$task->key;
        User::whereIn('employee_id', $ids)->get()
            ->filter(fn (User $u) => $u->can('view', $task->project))
            ->each(fn (User $u) => $u->notify(new WorkNotification($title, $body, $link)));
    }

    private function name(?string $employeeId): string
    {
        return $employeeId ? (Employee::find($employeeId)?->name ?? 'Someone') : 'System Admin';
    }
}
