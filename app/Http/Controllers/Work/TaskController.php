<?php

namespace App\Http\Controllers\Work;

use App\Domain\Work\Actions\CreateTask;
use App\Domain\Work\Actions\DeleteTask;
use App\Domain\Work\Actions\LogTime;
use App\Domain\Work\Actions\MoveTask;
use App\Domain\Work\Actions\TaskExtras;
use App\Domain\Work\Actions\UpdateTask;
use App\Http\Controllers\Controller;
use App\Http\Requests\Work\BulkTaskRequest;
use App\Http\Requests\Work\StoreTaskRequest;
use App\Http\Requests\Work\TaskActionRequest;
use App\Http\Requests\Work\TimeEntryRequest;
use App\Http\Requests\Work\UpdateTaskRequest;
use App\Http\Requests\Work\WorkRules;
use App\Models\Attachment;
use App\Models\BoardColumn;
use App\Models\Project;
use App\Models\Subtask;
use App\Models\Task;
use App\Models\TaskComment;
use App\Models\TaskTimeEntry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

class TaskController extends Controller
{
    public function store(StoreTaskRequest $request, CreateTask $create): RedirectResponse
    {
        $project = Project::findOrFail($request->validated('project_id'));
        $task = $create($project, $request->validated(), $request->user()->employee_id);
        $path = parse_url(url()->previous(), PHP_URL_PATH) ?: route('work.board', $project, false);
        if ($request->boolean('stay')) {
            return redirect(self::previousPath($path, null))->with('success', "{$task->key} created.");
        }

        return redirect(self::previousPath($path, $task->key));
    }

    /** The page the request came from with its filters kept and `?task=` replaced (or dropped). */
    private static function previousPath(string $path, ?string $taskKey): string
    {
        parse_str((string) parse_url(url()->previous(), PHP_URL_QUERY), $query);
        unset($query['task']);
        if ($taskKey) {
            $query['task'] = $taskKey;
        }

        return $path.($query ? '?'.http_build_query($query) : '');
    }

    public function destroy(Task $task, DeleteTask $delete): RedirectResponse
    {
        Gate::authorize('delete', $task);
        $key = $task->key;
        $delete($task);

        return redirect(self::previousPath(parse_url(url()->previous(), PHP_URL_PATH) ?: route('work.projects', [], false), null), 303)
            ->with('success', "{$key} deleted.");
    }

    public function bulk(BulkTaskRequest $request, Project $project, UpdateTask $update, MoveTask $move): RedirectResponse
    {
        $data = $request->validated();
        $fields = Arr::only($data, ['assignee_id', 'priority', 'due_on']);
        $column = isset($data['column_id']) ? BoardColumn::findOrFail($data['column_id']) : null;
        $actor = $request->user()->employee_id;
        DB::transaction(function () use ($data, $fields, $column, $actor, $project, $update, $move) {
            foreach (Task::with('project')->where('project_id', $project->id)->whereIn('id', $data['ids'])->orderBy('number')->get() as $task) {
                if ($fields) {
                    $update($task, $fields, $actor);
                }
                if ($column && $task->column_id !== $column->id) {
                    $move($task, $column, null, $actor);
                }
            }
        });
        $n = count($data['ids']);

        return back()->with('success', $n === 1 ? '1 task updated.' : "{$n} tasks updated.");
    }

    public function logTime(TimeEntryRequest $request, Task $task, LogTime $log): RedirectResponse
    {
        $log->create($task, $request->user()->employee, $request->validated());

        return back();
    }

    public function updateTime(TimeEntryRequest $request, TaskTimeEntry $entry, LogTime $log): RedirectResponse
    {
        $log->update($entry, $request->validated());

        return back();
    }

    public function deleteTime(Request $request, TaskTimeEntry $entry, LogTime $log): RedirectResponse
    {
        Gate::authorize('delete', $entry);
        $log->delete($entry, $request->user()->employee_id);

        return back();
    }

    public function update(UpdateTaskRequest $request, Task $task, UpdateTask $update): RedirectResponse
    {
        $update($task, $request->validated(), $request->user()->employee_id);

        return back();
    }

    public function move(TaskActionRequest $request, Task $task, MoveTask $move): RedirectResponse
    {
        $move($task, BoardColumn::findOrFail($request->validated('column_id')), $request->validated('position'), $request->user()->employee_id);

        return back();
    }

    public function addSubtask(TaskActionRequest $request, Task $task, TaskExtras $extras): RedirectResponse
    {
        $extras->addSubtask($task, $request->validated('title'), $request->user()->employee_id);

        return back();
    }

    public function toggleSubtask(TaskActionRequest $request, Subtask $subtask, TaskExtras $extras): RedirectResponse
    {
        $extras->toggleSubtask($subtask, $request->user()->employee_id);

        return back();
    }

    public function updateSubtask(TaskActionRequest $request, Subtask $subtask, TaskExtras $extras): RedirectResponse
    {
        $extras->renameSubtask($subtask, $request->validated('title'), $request->user()->employee_id);

        return back();
    }

    public function deleteSubtask(TaskActionRequest $request, Subtask $subtask, TaskExtras $extras): RedirectResponse
    {
        $extras->deleteSubtask($subtask, $request->user()->employee_id);

        return back();
    }

    public function updateComment(Request $request, TaskComment $comment, TaskExtras $extras): RedirectResponse
    {
        Gate::authorize('update', $comment);
        $extras->updateComment($comment, $request->validate(['body' => ['required', 'string', 'max:'.WorkRules::TEXT_MAX]], ['body.required' => 'Write a comment.'])['body']);

        return back();
    }

    public function deleteComment(Request $request, TaskComment $comment, TaskExtras $extras): RedirectResponse
    {
        Gate::authorize('delete', $comment);
        $extras->deleteComment($comment, $request->user()->employee_id);

        return back();
    }

    public function comment(TaskActionRequest $request, Task $task, TaskExtras $extras): RedirectResponse
    {
        $extras->addComment($task, $request->validated('body'), $request->file('files', []), $request->user()->employee_id);

        return back();
    }

    public function attach(TaskActionRequest $request, Task $task, TaskExtras $extras): RedirectResponse
    {
        $extras->addAttachment($task, $request->file('file'), $request->user()->employee_id);

        return back();
    }

    /** Files on a comment follow the comment's rules; files on the task belong to everyone who works on it. */
    public function deleteAttachment(Request $request, Attachment $attachment, TaskExtras $extras): RedirectResponse
    {
        $task = self::taskOf($attachment);
        $attachment->attachable_type === 'task_comment'
            ? Gate::authorize('delete', TaskComment::findOrFail($attachment->attachable_id))
            : Gate::authorize('update', $task);
        $extras->deleteAttachment($attachment, $task, $request->user()->employee_id);

        return back();
    }

    private static function taskOf(Attachment $attachment): Task
    {
        $task = match ($attachment->attachable_type) {
            'task' => Task::find($attachment->attachable_id),
            'task_comment' => TaskComment::find($attachment->attachable_id)?->task,
            default => null,
        };
        abort_unless($task, 404);

        return $task;
    }

    public function download(Request $request, Attachment $attachment): BinaryFileResponse
    {
        Gate::authorize('view', self::taskOf($attachment));

        // The stored type is what the uploader's browser claimed. Only plain images and PDFs open in the tab; anything else
        // (HTML, SVG) could run script as this site, so it downloads.
        $inline = in_array($attachment->mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'application/pdf'], true);
        $path = Storage::disk('local')->path($attachment->path);
        abort_unless(is_file($path), 404);

        return response()->file($path, [
            'Content-Type' => $inline ? $attachment->mime : 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => HeaderUtils::makeDisposition($inline ? 'inline' : 'attachment',
                str_replace(['/', '\\'], '-', $attachment->name), Str::ascii(str_replace(['/', '\\', '%'], '-', $attachment->name)) ?: 'file'),
        ]);
    }
}
