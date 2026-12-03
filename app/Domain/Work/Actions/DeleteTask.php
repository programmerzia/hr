<?php

namespace App\Domain\Work\Actions;

use App\Models\Attachment;
use App\Models\Task;
use App\Models\TaskComment;
use App\Models\TaskTimeEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Deletes a task with its comments and files. Recorded time is kept for good, so a task that has any cannot be deleted. */
class DeleteTask
{
    public const BLOCKED = 'This task has recorded time, so it cannot be deleted. Move it to a done column instead.';

    public function __construct(private MoveTask $move, private TaskExtras $extras) {}

    public function __invoke(Task $task): void
    {
        $files = DB::transaction(function () use ($task) {
            Task::whereKey($task->id)->lockForUpdate()->first();
            if (TaskTimeEntry::where('task_id', $task->id)->exists()) {
                throw ValidationException::withMessages(['task' => self::BLOCKED]);
            }
            $this->move->stopTimers($task);
            $files = Attachment::where(fn ($q) => $q->where('attachable_type', 'task')->where('attachable_id', $task->id))
                ->orWhere(fn ($q) => $q->where('attachable_type', 'task_comment')->whereIn('attachable_id', TaskComment::where('task_id', $task->id)->select('id')))
                ->get();
            Attachment::whereIn('id', $files->pluck('id'))->delete();
            $task->delete();

            return $files;
        });
        $this->extras->deleteFiles($files);
    }
}
