<?php

namespace App\Domain\Work\Actions;

use App\Domain\Work\Services\TaskNotifier;
use App\Models\Attachment;
use App\Models\Subtask;
use App\Models\Task;
use App\Models\TaskComment;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Subtasks, comments and attachments of a task. */
class TaskExtras
{
    public function __construct(private LogTaskActivity $log, private TaskNotifier $notify) {}

    public function addSubtask(Task $task, string $title, ?string $actorId): void
    {
        $title = trim($title);
        Subtask::create(['task_id' => $task->id, 'title' => $title, 'done' => false, 'position' => (int) Subtask::where('task_id', $task->id)->max('position') + 1]);
        ($this->log)($task->id, $actorId, "added subtask \"{$title}\"");
    }

    public function toggleSubtask(Subtask $sub, ?string $actorId): void
    {
        $was = $sub->done;
        $sub->update(['done' => ! $was]);
        ($this->log)($sub->task_id, $actorId, ($was ? 'reopened' : 'completed')." subtask \"{$sub->title}\"");
    }

    /** @param list<UploadedFile> $files */
    public function addComment(Task $task, ?string $body, array $files, ?string $actorId): TaskComment
    {
        $comment = TaskComment::create(['task_id' => $task->id, 'author_id' => $actorId, 'body' => trim((string) $body)]);
        ($this->log)($task->id, $actorId, 'commented');
        foreach ($files as $file) {
            $this->store($file, 'task_comment', $comment->id);
            ($this->log)($task->id, $actorId, "attached {$file->getClientOriginalName()}");
        }

        $this->notify->commented($task, $comment);

        return $comment;
    }

    public function updateComment(TaskComment $comment, string $body): void
    {
        $comment->update(['body' => trim($body)]);
    }

    public function deleteComment(TaskComment $comment, ?string $actorId): void
    {
        $files = Attachment::where('attachable_type', 'task_comment')->where('attachable_id', $comment->id)->get();
        DB::transaction(function () use ($comment, $files, $actorId) {
            Attachment::whereIn('id', $files->pluck('id'))->delete();
            $comment->delete();
            ($this->log)($comment->task_id, $actorId, 'deleted a comment');
        });
        $this->deleteFiles($files);
    }

    public function renameSubtask(Subtask $sub, string $title, ?string $actorId): void
    {
        $title = trim($title);
        if ($title !== $sub->title) {
            ($this->log)($sub->task_id, $actorId, "renamed subtask \"{$sub->title}\" to \"{$title}\"");
            $sub->update(['title' => $title]);
        }
    }

    public function deleteSubtask(Subtask $sub, ?string $actorId): void
    {
        $sub->delete();
        ($this->log)($sub->task_id, $actorId, "deleted subtask \"{$sub->title}\"");
    }

    public function deleteAttachment(Attachment $a, Task $task, ?string $actorId): void
    {
        $a->delete();
        ($this->log)($task->id, $actorId, "deleted {$a->name}");
        $this->deleteFiles(collect([$a]));
    }

    /** Files go last, after the rows are gone for good. @param Collection<int, Attachment> $files */
    public function deleteFiles(Collection $files): void
    {
        Storage::disk('local')->delete($files->pluck('path')->filter()->all());
    }

    public function addAttachment(Task $task, UploadedFile $file, ?string $actorId): Attachment
    {
        $a = $this->store($file, 'task', $task->id);
        ($this->log)($task->id, $actorId, "attached {$a->name}");

        return $a;
    }

    private function store(UploadedFile $file, string $type, string $id): Attachment
    {
        return Attachment::create([
            'attachable_type' => $type,
            'attachable_id' => $id,
            'name' => $file->getClientOriginalName() ?: 'pasted-image.png',
            'mime' => $file->getClientMimeType() ?: 'application/octet-stream',
            'size' => $file->getSize(),
            'path' => $file->store('attachments', 'local'),
        ]);
    }
}
