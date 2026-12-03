<?php

use App\Domain\Attendance\Actions\StartWork;
use App\Domain\Billing\Services\TrackedTime;
use App\Domain\Work\Actions\DeleteTask;
use App\Models\Attachment;
use App\Models\BoardColumn;
use App\Models\Label;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Subtask;
use App\Models\Task;
use App\Models\TaskComment;
use App\Models\TaskTimeEntry;
use App\Models\User;
use App\Support\Access;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

function upgradeSysAdmin(): User
{
    Access::sync();

    return User::factory()->systemAdmin()->create()->fresh();
}

/** PULSE: lead (team lead), one member, one outsider. Columns To do (open) and Done. Task PULSE-1 reported by the lead, assigned to the member. */
function upgradeFixture(): array
{
    $lead = makeUser('team_lead');
    $member = makeUser('employee');
    $outsider = makeUser('employee');
    $project = Project::factory()->create(['key' => 'PULSE', 'lead_employee_id' => $lead->employee_id]);
    ProjectMember::create(['project_id' => $project->id, 'employee_id' => $lead->employee_id]);
    ProjectMember::create(['project_id' => $project->id, 'employee_id' => $member->employee_id]);
    $todo = BoardColumn::factory()->create(['project_id' => $project->id, 'name' => 'To do', 'position' => 0]);
    $done = BoardColumn::factory()->create(['project_id' => $project->id, 'name' => 'Done', 'position' => 1, 'is_done' => true]);
    $task = Task::factory()->create([
        'project_id' => $project->id, 'number' => 1, 'column_id' => $todo->id, 'reporter_id' => $lead->employee_id,
        'assignee_id' => $member->employee_id,
    ]);

    return compact('lead', 'member', 'outsider', 'project', 'todo', 'done', 'task');
}

function upgradeManager(Project $project): User
{
    $manager = makeUser('employee');
    ProjectMember::create(['project_id' => $project->id, 'employee_id' => $manager->employee_id, 'role' => 'manager']);

    return $manager;
}

// 1
test('System Admin with no employee can estimate, move, comment, add and toggle subtasks and create tasks', function () {
    ['project' => $project, 'todo' => $todo, 'done' => $done, 'task' => $task] = upgradeFixture();
    $admin = upgradeSysAdmin();

    $this->actingAs($admin)->patch(route('work.tasks.update', $task), ['estimate_minutes' => 90])->assertSessionHasNoErrors()->assertRedirect();
    $this->assertDatabaseHas('tasks', ['id' => $task->id, 'estimate_minutes' => 90]);

    $this->actingAs($admin)->post(route('work.tasks.move', $task), ['column_id' => $done->id, 'position' => 0])->assertSessionHasNoErrors()->assertRedirect();
    $this->assertDatabaseHas('tasks', ['id' => $task->id, 'column_id' => $done->id]);

    $this->actingAs($admin)->post(route('work.tasks.comments', $task), ['body' => 'Checked by admin'])->assertSessionHasNoErrors()->assertRedirect();
    $this->assertDatabaseHas('task_comments', ['task_id' => $task->id, 'body' => 'Checked by admin', 'author_id' => null]);

    $this->actingAs($admin)->post(route('work.tasks.subtasks.store', $task), ['title' => 'Draft the spec'])->assertSessionHasNoErrors()->assertRedirect();
    $sub = Subtask::where('task_id', $task->id)->firstOrFail();
    $this->actingAs($admin)->post(route('work.subtasks.toggle', $sub))->assertRedirect();
    $this->assertDatabaseHas('subtasks', ['id' => $sub->id, 'done' => true]);

    $this->actingAs($admin)->post(route('work.tasks.store'), ['project_id' => $project->id, 'title' => 'Admin task', 'column_id' => $todo->id])
        ->assertSessionHasNoErrors()->assertRedirect();
    $this->assertDatabaseHas('tasks', ['title' => 'Admin task', 'project_id' => $project->id, 'reporter_id' => null]);
    $this->assertDatabaseHas('task_activity', ['task_id' => $task->id, 'actor_id' => null, 'text' => 'commented']);
});

// 2
test('estimate 60000 minutes is accepted; 60001 and a huge number are validation errors, not server errors', function () {
    ['member' => $member, 'project' => $project, 'todo' => $todo, 'task' => $task] = upgradeFixture();

    $this->actingAs($member)->patch(route('work.tasks.update', $task), ['estimate_minutes' => 60000])
        ->assertSessionHasNoErrors()->assertRedirect();
    $this->assertDatabaseHas('tasks', ['id' => $task->id, 'estimate_minutes' => 60000]);

    foreach ([60001, 5999999999940] as $minutes) {
        $this->actingAs($member)->patch(route('work.tasks.update', $task), ['estimate_minutes' => $minutes])
            ->assertSessionHasErrors('estimate_minutes');
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'estimate_minutes' => 60000]);
    }

    $this->actingAs($member)->post(route('work.tasks.store'), ['project_id' => $project->id, 'title' => 'Huge', 'column_id' => $todo->id, 'estimate_minutes' => 5999999999940])
        ->assertSessionHasErrors('estimate_minutes');
    $this->assertDatabaseMissing('tasks', ['title' => 'Huge']);
});

// 3
test('assigning a non-member adds them as a member, they can open the board and get one task notification', function () {
    ['lead' => $lead, 'outsider' => $outsider, 'project' => $project, 'task' => $task] = upgradeFixture();

    $this->actingAs($outsider)->get(route('work.board', $project))->assertForbidden();

    $this->actingAs($lead)->patch(route('work.tasks.update', $task), ['assignee_id' => $outsider->employee_id])
        ->assertSessionHasNoErrors()->assertRedirect();

    $this->assertDatabaseHas('project_members', ['project_id' => $project->id, 'employee_id' => $outsider->employee_id, 'role' => 'member']);
    $this->assertDatabaseHas('tasks', ['id' => $task->id, 'assignee_id' => $outsider->employee_id]);

    $this->actingAs($outsider)->get(route('work.board', $project))->assertOk();

    expect($outsider->notifications()->count())->toBe(1)
        ->and($outsider->notifications()->first()->data['kind'])->toBe('task');
    $this->assertDatabaseCount('notifications', 1);
});

test('assigning yourself notifies nobody', function () {
    ['lead' => $lead, 'task' => $task] = upgradeFixture();

    $this->actingAs($lead)->patch(route('work.tasks.update', $task), ['assignee_id' => $lead->employee_id])
        ->assertSessionHasNoErrors()->assertRedirect();

    $this->assertDatabaseHas('tasks', ['id' => $task->id, 'assignee_id' => $lead->employee_id]);
    $this->assertDatabaseCount('notifications', 0);
});

test('a resigned employee cannot be assigned', function () {
    ['lead' => $lead, 'member' => $member, 'project' => $project, 'task' => $task] = upgradeFixture();
    $gone = makeUser('employee', ['status' => 'resigned']);

    $this->actingAs($lead)->patch(route('work.tasks.update', $task), ['assignee_id' => $gone->employee_id])
        ->assertSessionHasErrors('assignee_id');

    $this->assertDatabaseHas('tasks', ['id' => $task->id, 'assignee_id' => $member->employee_id]);
    $this->assertDatabaseMissing('project_members', ['project_id' => $project->id, 'employee_id' => $gone->employee_id]);
    $this->assertDatabaseCount('notifications', 0);
});

// 4
test('assignee lists hold every active employee, not only members, and no resigned ones', function () {
    ['member' => $member, 'project' => $project] = upgradeFixture();
    $stranger = makeUser('employee');
    $gone = makeUser('employee', ['status' => 'resigned']);

    $includesStrangerNotGone = fn ($rows) => collect($rows)->pluck('id')->contains($stranger->employee_id)
        && ! collect($rows)->pluck('id')->contains($gone->employee_id);

    $this->actingAs($member)->get(route('work.board', $project).'?task=PULSE-1')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('assignees', $includesStrangerNotGone)
            ->where('task.assignees', $includesStrangerNotGone));
});

// 5
test('a project manager can patch the project, add members and change roles', function () {
    ['project' => $project, 'outsider' => $outsider] = upgradeFixture();
    $manager = upgradeManager($project);
    $newbie = makeUser('employee');

    $this->actingAs($manager)->patch(route('work.projects.update', $project), ['name' => 'Pulse Two'])
        ->assertSessionHasNoErrors()->assertRedirect();
    $this->assertDatabaseHas('projects', ['id' => $project->id, 'name' => 'Pulse Two']);

    $this->actingAs($manager)->post(route('work.projects.members.add', $project), ['employee_id' => $newbie->employee_id])
        ->assertSessionHasNoErrors()->assertRedirect();
    $this->assertDatabaseHas('project_members', ['project_id' => $project->id, 'employee_id' => $newbie->employee_id, 'role' => 'member']);

    $this->actingAs($manager)->patch(route('work.projects.members.update', [$project, $newbie->employee_id]), ['role' => 'manager'])
        ->assertSessionHasNoErrors()->assertRedirect();
    $this->assertDatabaseHas('project_members', ['project_id' => $project->id, 'employee_id' => $newbie->employee_id, 'role' => 'manager']);
});

test('a plain member and an outsider get 403 on project, member and role changes', function () {
    ['member' => $member, 'outsider' => $outsider, 'project' => $project] = upgradeFixture();
    $newbie = makeUser('employee');
    ProjectMember::create(['project_id' => $project->id, 'employee_id' => $newbie->employee_id]);

    $this->actingAs($member)->patch(route('work.projects.update', $project), ['name' => 'Hacked'])->assertForbidden();
    $this->actingAs($member)->post(route('work.projects.members.add', $project), ['employee_id' => $outsider->employee_id])->assertForbidden();
    $this->actingAs($member)->patch(route('work.projects.members.update', [$project, $newbie->employee_id]), ['role' => 'manager'])->assertForbidden();

    $this->actingAs($outsider)->patch(route('work.projects.update', $project), ['name' => 'Hacked'])->assertForbidden();
    $this->actingAs($outsider)->post(route('work.projects.members.add', $project), ['employee_id' => $outsider->employee_id])->assertForbidden();

    $this->assertDatabaseHas('projects', ['id' => $project->id, 'name' => $project->name]);
    $this->assertDatabaseHas('project_members', ['project_id' => $project->id, 'employee_id' => $newbie->employee_id, 'role' => 'member']);
    $this->assertDatabaseMissing('project_members', ['project_id' => $project->id, 'employee_id' => $outsider->employee_id]);
});

test('an existing manager who is assigned a task keeps the manager role', function () {
    ['lead' => $lead, 'project' => $project, 'task' => $task] = upgradeFixture();
    $manager = upgradeManager($project);

    $this->actingAs($lead)->patch(route('work.tasks.update', $task), ['assignee_id' => $manager->employee_id])
        ->assertSessionHasNoErrors()->assertRedirect();

    $this->assertDatabaseHas('tasks', ['id' => $task->id, 'assignee_id' => $manager->employee_id]);
    $this->assertDatabaseHas('project_members', ['project_id' => $project->id, 'employee_id' => $manager->employee_id, 'role' => 'manager']);
});

// 6
test('manual time: the owner creates, edits and deletes an own entry', function () {
    ['member' => $member, 'task' => $task] = upgradeFixture();
    $today = now()->toDateString();

    $this->actingAs($member)->post(route('work.tasks.time.store', $task), ['minutes' => 90, 'spent_on' => $today, 'note' => 'Review'])
        ->assertSessionHasNoErrors()->assertRedirect();
    $entry = TaskTimeEntry::where('task_id', $task->id)->firstOrFail();
    $this->assertDatabaseHas('task_time_entries', ['id' => $entry->id, 'employee_id' => $member->employee_id, 'source' => 'manual', 'seconds' => 5400]);

    $this->actingAs($member)->patch(route('work.time.update', $entry), ['minutes' => 45, 'spent_on' => $today])
        ->assertSessionHasNoErrors()->assertRedirect();
    $this->assertDatabaseHas('task_time_entries', ['id' => $entry->id, 'seconds' => 2700]);

    $this->actingAs($member)->delete(route('work.time.destroy', $entry))->assertRedirect();
    $this->assertDatabaseMissing('task_time_entries', ['id' => $entry->id]);
});

test('another member cannot edit or delete someone else\'s manual time', function () {
    ['member' => $member, 'project' => $project, 'task' => $task] = upgradeFixture();
    $other = makeUser('employee');
    ProjectMember::create(['project_id' => $project->id, 'employee_id' => $other->employee_id]);
    $this->actingAs($member)->post(route('work.tasks.time.store', $task), ['minutes' => 30, 'spent_on' => now()->toDateString()]);
    $entry = TaskTimeEntry::where('task_id', $task->id)->firstOrFail();

    $this->actingAs($other)->patch(route('work.time.update', $entry), ['minutes' => 5, 'spent_on' => now()->toDateString()])->assertForbidden();
    $this->actingAs($other)->delete(route('work.time.destroy', $entry))->assertForbidden();

    $this->assertDatabaseHas('task_time_entries', ['id' => $entry->id, 'seconds' => 1800]);
});

test('a project manager can delete manual time of a member but not edit it', function () {
    ['member' => $member, 'project' => $project, 'task' => $task] = upgradeFixture();
    $manager = upgradeManager($project);
    $this->actingAs($member)->post(route('work.tasks.time.store', $task), ['minutes' => 30, 'spent_on' => now()->toDateString()]);
    $entry = TaskTimeEntry::where('task_id', $task->id)->firstOrFail();

    $this->actingAs($manager)->patch(route('work.time.update', $entry), ['minutes' => 5, 'spent_on' => now()->toDateString()])->assertForbidden();
    $this->assertDatabaseHas('task_time_entries', ['id' => $entry->id, 'seconds' => 1800]);

    $this->actingAs($manager)->delete(route('work.time.destroy', $entry))->assertRedirect();
    $this->assertDatabaseMissing('task_time_entries', ['id' => $entry->id]);
});

test('manual time rejects a future date, 0 minutes and 1441 minutes', function () {
    ['member' => $member, 'task' => $task] = upgradeFixture();

    $this->actingAs($member)->post(route('work.tasks.time.store', $task), ['minutes' => 30, 'spent_on' => now()->addDay()->toDateString()])
        ->assertSessionHasErrors('spent_on');
    $this->actingAs($member)->post(route('work.tasks.time.store', $task), ['minutes' => 0, 'spent_on' => now()->toDateString()])
        ->assertSessionHasErrors('minutes');
    $this->actingAs($member)->post(route('work.tasks.time.store', $task), ['minutes' => 1441, 'spent_on' => now()->toDateString()])
        ->assertSessionHasErrors('minutes');

    $this->assertDatabaseCount('task_time_entries', 0);
});

test('manual time over 24 hours on one day is refused, also through an edit', function () {
    ['member' => $member, 'task' => $task] = upgradeFixture();
    $today = now()->toDateString();

    $this->actingAs($member)->post(route('work.tasks.time.store', $task), ['minutes' => 1400, 'spent_on' => $today])->assertSessionHasNoErrors();
    $this->actingAs($member)->post(route('work.tasks.time.store', $task), ['minutes' => 100, 'spent_on' => $today])->assertSessionHasErrors('minutes');
    $this->assertDatabaseCount('task_time_entries', 1);

    $this->actingAs($member)->post(route('work.tasks.time.store', $task), ['minutes' => 40, 'spent_on' => $today])->assertSessionHasNoErrors();
    $forty = TaskTimeEntry::where('seconds', 2400)->firstOrFail();

    $this->actingAs($member)->patch(route('work.time.update', $forty), ['minutes' => 41, 'spent_on' => $today])->assertSessionHasErrors('minutes');
    $this->assertDatabaseHas('task_time_entries', ['id' => $forty->id, 'seconds' => 2400]);
});

test('System Admin cannot log or edit time, but manages projects and so may delete a manual entry', function () {
    ['member' => $member, 'task' => $task] = upgradeFixture();
    $admin = upgradeSysAdmin();
    $this->actingAs($member)->post(route('work.tasks.time.store', $task), ['minutes' => 30, 'spent_on' => now()->toDateString()]);
    $entry = TaskTimeEntry::where('task_id', $task->id)->firstOrFail();

    $this->actingAs($admin)->post(route('work.tasks.time.store', $task), ['minutes' => 30, 'spent_on' => now()->toDateString()])->assertForbidden();
    $this->actingAs($admin)->patch(route('work.time.update', $entry), ['minutes' => 5, 'spent_on' => now()->toDateString()])->assertForbidden();
    $this->actingAs($admin)->delete(route('work.time.destroy', $entry))->assertRedirect();

    $this->assertDatabaseCount('task_time_entries', 0);
});

test('timer entries cannot be edited or deleted from the task', function () {
    ['member' => $member, 'task' => $task] = upgradeFixture();
    $timer = TaskTimeEntry::create([
        'task_id' => $task->id, 'employee_id' => $member->employee_id, 'source' => 'timer',
        'started_at' => now()->subHour(), 'ended_at' => now(), 'seconds' => 3600,
    ]);

    $this->actingAs($member)->patch(route('work.time.update', $timer), ['minutes' => 5, 'spent_on' => now()->toDateString()])->assertForbidden();
    $this->actingAs($member)->delete(route('work.time.destroy', $timer))->assertForbidden();

    $this->assertDatabaseHas('task_time_entries', ['id' => $timer->id, 'seconds' => 3600]);
});

// 7
test('manual time counts in task and overview totals but not in billing minutes or My day entries', function () {
    $this->travelTo(now()->setTime(12, 0));
    ['member' => $member, 'lead' => $lead, 'project' => $project, 'task' => $task] = upgradeFixture();

    $this->actingAs($member)->post(route('work.tasks.time.store', $task), ['minutes' => 60, 'spent_on' => now()->toDateString(), 'note' => 'Manual'])
        ->assertSessionHasNoErrors();
    $manual = TaskTimeEntry::where('task_id', $task->id)->where('source', 'manual')->firstOrFail();
    // A timer entry on the same task, so the positive control for billing and My day is present too.
    TaskTimeEntry::create([
        'task_id' => $task->id, 'employee_id' => $member->employee_id, 'source' => 'timer',
        'started_at' => now()->subMinutes(10), 'ended_at' => now(), 'seconds' => 600,
    ]);

    $this->actingAs($member)->get(route('work.board', $project).'?task=PULSE-1')
        ->assertInertia(fn (Assert $page) => $page->where('task.tracked_seconds', 4200));

    $this->actingAs($lead)->get(route('work.overview', $project))
        ->assertInertia(fn (Assert $page) => $page->component('Work/OverviewPage')->where('overview.tracked_seconds', 4200));

    expect(TrackedTime::minutes($member->employee_id, (int) now()->year, (int) now()->month))->toBe(10);

    $this->actingAs($member)->get(route('attendance.my-day'))->assertInertia(fn (Assert $page) => $page
        ->has('task_entries', 1)
        ->where('task_entries', fn ($rows) => collect($rows)->doesntContain(fn ($r) => ($r['id'] ?? null) === $manual->id)));
});

// 8
test('timer: starting on a task while working counts up, and moving it to a done column stops it', function () {
    ['member' => $member, 'outsider' => $outsider, 'project' => $project, 'done' => $done, 'task' => $task] = upgradeFixture();
    $admin = upgradeSysAdmin();
    $this->travelTo(now()->setTime(10, 0));
    app(StartWork::class)($member->employee);

    $this->actingAs($member)->post(route('attendance.current-task'), ['task_id' => $task->id])->assertRedirect();
    $this->travelTo(now()->addMinutes(10));

    $this->actingAs($member)->get(route('work.board', $project).'?task=PULSE-1')->assertInertia(fn (Assert $page) => $page
        ->where('task.timer.running', true)
        ->where('task.timer.running_seconds', 600)
        ->where('task.tracked_seconds', 600)
        ->where('task.timer.is_current', true));

    $this->actingAs($member)->post(route('work.tasks.move', $task), ['column_id' => $done->id, 'position' => 0])->assertRedirect();

    $this->assertDatabaseHas('employees', ['id' => $member->employee_id, 'current_task_id' => null]);
    $this->assertDatabaseHas('task_time_entries', ['task_id' => $task->id, 'employee_id' => $member->employee_id, 'source' => 'timer', 'seconds' => 600]);
    expect(TaskTimeEntry::where('task_id', $task->id)->whereNull('ended_at')->count())->toBe(0);

    $this->actingAs($outsider)->post(route('attendance.current-task'), ['task_id' => $task->id])->assertForbidden();
    $this->actingAs($admin)->post(route('attendance.current-task'), ['task_id' => $task->id])->assertForbidden();
});

// 9
test('a task with recorded time cannot be deleted and stays in place', function () {
    ['lead' => $lead, 'task' => $task] = upgradeFixture();
    $this->actingAs($lead)->post(route('work.tasks.time.store', $task), ['minutes' => 30, 'spent_on' => now()->toDateString()]);

    $this->actingAs($lead)->delete(route('work.tasks.destroy', $task))
        ->assertSessionHasErrors(['task' => DeleteTask::BLOCKED]);

    $this->assertDatabaseHas('tasks', ['id' => $task->id]);
});

test('the reporter can delete a task with no time', function () {
    ['lead' => $lead, 'task' => $task] = upgradeFixture();

    $this->actingAs($lead)->delete(route('work.tasks.destroy', $task))->assertRedirect();

    $this->assertDatabaseMissing('tasks', ['id' => $task->id]);
});

test('a project manager can delete a task they did not report', function () {
    ['project' => $project, 'task' => $task] = upgradeFixture();
    $manager = upgradeManager($project);

    $this->actingAs($manager)->delete(route('work.tasks.destroy', $task))->assertRedirect();

    $this->assertDatabaseMissing('tasks', ['id' => $task->id]);
});

test('another member who is neither reporter nor manager gets 403 on delete', function () {
    ['member' => $member, 'task' => $task] = upgradeFixture();

    $this->actingAs($member)->delete(route('work.tasks.destroy', $task))->assertForbidden();

    $this->assertDatabaseHas('tasks', ['id' => $task->id]);
});

test('deleting a task removes its comment attachment file from the local disk', function () {
    Storage::fake('local');
    ['member' => $member, 'lead' => $lead, 'task' => $task] = upgradeFixture();

    $this->actingAs($member)->post(route('work.tasks.comments', $task), [
        'body' => 'See file', 'files' => [UploadedFile::fake()->create('spec.pdf', 20, 'application/pdf')],
    ])->assertSessionHasNoErrors();

    $attachment = Attachment::where('attachable_type', 'task_comment')->firstOrFail();
    Storage::disk('local')->assertExists($attachment->path);

    $this->actingAs($lead)->delete(route('work.tasks.destroy', $task))->assertRedirect();

    $this->assertDatabaseMissing('tasks', ['id' => $task->id]);
    $this->assertDatabaseMissing('attachments', ['id' => $attachment->id]);
    Storage::disk('local')->assertMissing($attachment->path);
});

// 10
test('deleting a column moves its tasks to the chosen column', function () {
    ['lead' => $lead, 'project' => $project, 'todo' => $todo, 'task' => $task] = upgradeFixture();
    $review = BoardColumn::factory()->create(['project_id' => $project->id, 'name' => 'Review', 'position' => 2]);

    $this->actingAs($lead)->delete(route('work.columns.destroy', $todo), ['move_to' => $review->id])->assertSessionHasNoErrors()->assertRedirect();

    $this->assertDatabaseMissing('board_columns', ['id' => $todo->id]);
    $this->assertDatabaseHas('tasks', ['id' => $task->id, 'column_id' => $review->id]);
});

test('the last done column cannot be deleted and the last open column cannot be switched', function () {
    ['lead' => $lead, 'todo' => $todo, 'done' => $done] = upgradeFixture();

    $this->actingAs($lead)->delete(route('work.columns.destroy', $done), ['move_to' => $todo->id])->assertSessionHasErrors('move_to');
    $this->assertDatabaseHas('board_columns', ['id' => $done->id]);

    $this->actingAs($lead)->patch(route('work.columns.update', $todo), ['is_done' => true])->assertSessionHasErrors('is_done');
    $this->assertDatabaseHas('board_columns', ['id' => $todo->id, 'is_done' => false]);

    $this->actingAs($lead)->patch(route('work.columns.update', $done), ['is_done' => false])->assertSessionHasErrors('is_done');
    $this->assertDatabaseHas('board_columns', ['id' => $done->id, 'is_done' => true]);
});

test('a column move_to from another project is rejected', function () {
    ['lead' => $lead, 'project' => $project, 'todo' => $todo, 'task' => $task] = upgradeFixture();
    $review = BoardColumn::factory()->create(['project_id' => $project->id, 'name' => 'Review', 'position' => 2]);
    $other = Project::factory()->create(['key' => 'OTHER', 'lead_employee_id' => $lead->employee_id]);
    $foreign = BoardColumn::factory()->create(['project_id' => $other->id, 'name' => 'Elsewhere', 'position' => 0]);

    $this->actingAs($lead)->delete(route('work.columns.destroy', $review), ['move_to' => $foreign->id])->assertSessionHasErrors('move_to');

    $this->assertDatabaseHas('board_columns', ['id' => $review->id]);
    $this->assertDatabaseHas('tasks', ['id' => $task->id, 'column_id' => $todo->id]);
});

// 11
test('a project label can be created; a duplicate of a shared label is rejected', function () {
    ['lead' => $lead, 'project' => $project] = upgradeFixture();
    Label::create(['name' => 'Urgent', 'color' => 'danger', 'project_id' => null]);

    $this->actingAs($lead)->post(route('work.projects.labels.store', $project), ['name' => 'Bug', 'color' => 'warning'])->assertSessionHasNoErrors()->assertRedirect();
    $this->assertDatabaseHas('labels', ['project_id' => $project->id, 'name' => 'Bug', 'color' => 'warning']);

    $this->actingAs($lead)->post(route('work.projects.labels.store', $project), ['name' => 'Urgent', 'color' => 'info'])->assertSessionHasErrors('name');
    $this->assertDatabaseCount('labels', 2);
});

test('a shared label cannot be deleted from a project (403)', function () {
    ['lead' => $lead] = upgradeFixture();
    $shared = Label::create(['name' => 'Urgent', 'color' => 'danger', 'project_id' => null]);

    $this->actingAs($lead)->delete(route('work.labels.destroy', $shared))->assertForbidden();

    $this->assertDatabaseHas('labels', ['id' => $shared->id]);
});

test('a label of another project cannot be put on a task', function () {
    ['lead' => $lead, 'project' => $project] = upgradeFixture();
    $other = Project::factory()->create(['key' => 'OTHER', 'lead_employee_id' => $lead->employee_id]);
    $foreign = Label::create(['name' => 'Foreign', 'color' => 'info', 'project_id' => $other->id]);
    $own = Label::create(['name' => 'Own', 'color' => 'info', 'project_id' => $project->id]);
    $todo = BoardColumn::where('project_id', $project->id)->where('position', 0)->firstOrFail();

    $this->actingAs($lead)->post(route('work.tasks.store'), ['project_id' => $project->id, 'title' => 'Labelled', 'column_id' => $todo->id, 'label_ids' => [$foreign->id]])
        ->assertSessionHasErrors('label_ids.0');
    $this->assertDatabaseMissing('tasks', ['title' => 'Labelled']);

    $this->actingAs($lead)->post(route('work.tasks.store'), ['project_id' => $project->id, 'title' => 'Labelled', 'column_id' => $todo->id, 'label_ids' => [$own->id]])
        ->assertSessionHasNoErrors();
    $this->assertDatabaseHas('task_labels', ['label_id' => $own->id]);
});

// 12
test('bulk status and assignee change applies to every selected task of the project', function () {
    ['lead' => $lead, 'member' => $member, 'project' => $project, 'todo' => $todo, 'done' => $done, 'task' => $task] = upgradeFixture();
    $second = Task::factory()->create(['project_id' => $project->id, 'number' => 2, 'column_id' => $todo->id, 'reporter_id' => $lead->employee_id]);

    $this->actingAs($lead)->post(route('work.projects.tasks.bulk', $project), [
        'ids' => [$task->id, $second->id], 'column_id' => $done->id, 'assignee_id' => $member->employee_id,
    ])->assertSessionHasNoErrors()->assertRedirect();

    $this->assertDatabaseHas('tasks', ['id' => $task->id, 'column_id' => $done->id, 'assignee_id' => $member->employee_id]);
    $this->assertDatabaseHas('tasks', ['id' => $second->id, 'column_id' => $done->id, 'assignee_id' => $member->employee_id]);
});

test('bulk with a task id from another project is rejected and changes nothing', function () {
    ['lead' => $lead, 'project' => $project, 'todo' => $todo, 'task' => $task] = upgradeFixture();
    $other = Project::factory()->create(['key' => 'OTHER', 'lead_employee_id' => $lead->employee_id]);
    $foreign = Task::factory()->create(['project_id' => $other->id, 'number' => 1, 'reporter_id' => $lead->employee_id]);

    $this->actingAs($lead)->post(route('work.projects.tasks.bulk', $project), ['ids' => [$task->id, $foreign->id], 'priority' => 'high'])
        ->assertSessionHasErrors('ids.1');

    $this->assertDatabaseHas('tasks', ['id' => $task->id, 'priority' => 'medium', 'column_id' => $todo->id]);
    $this->assertDatabaseHas('tasks', ['id' => $foreign->id, 'priority' => 'medium']);
});

test('bulk by an outsider is 403', function () {
    ['outsider' => $outsider, 'project' => $project, 'task' => $task] = upgradeFixture();

    $this->actingAs($outsider)->post(route('work.projects.tasks.bulk', $project), ['ids' => [$task->id], 'priority' => 'high'])->assertForbidden();

    $this->assertDatabaseHas('tasks', ['id' => $task->id, 'priority' => 'medium']);
});

// 13
test('a project key is stored upper-cased and its board opens on a task by that key', function () {
    $admin = upgradeSysAdmin();
    $lead = makeUser('team_lead');

    $this->actingAs($admin)->post(route('work.projects.store'), [
        'name' => 'Bato project', 'key' => 'bato2', 'billing_type' => 'internal', 'lead_employee_id' => $lead->employee_id,
    ])->assertSessionHasNoErrors()->assertRedirect();

    $project = Project::where('key', 'BATO2')->firstOrFail();
    $this->assertDatabaseHas('projects', ['id' => $project->id, 'key' => 'BATO2']);

    $todo = BoardColumn::where('project_id', $project->id)->orderBy('position')->firstOrFail();
    $task = Task::factory()->create(['project_id' => $project->id, 'number' => 1, 'column_id' => $todo->id, 'reporter_id' => $lead->employee_id]);

    $this->actingAs($admin)->get(route('work.board', $project).'?task=BATO2-1')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('project.key', 'BATO2')->where('task.id', $task->id));
});

test('project keys outside 2 to 10 letters or digits are rejected', function () {
    $admin = upgradeSysAdmin();
    $lead = makeUser('team_lead');

    foreach (['A', '2AB', 'ABCDEFGHIJK'] as $key) {
        $this->actingAs($admin)->post(route('work.projects.store'), [
            'name' => 'Bad key', 'key' => $key, 'billing_type' => 'internal', 'lead_employee_id' => $lead->employee_id,
        ])->assertSessionHasErrors('key');
    }

    $this->assertDatabaseCount('projects', 0);
});

test('member_ids get the member role and manager_ids get the manager role at creation', function () {
    $admin = upgradeSysAdmin();
    $lead = makeUser('team_lead');
    $member = makeUser('employee');
    $manager = makeUser('employee');

    $this->actingAs($admin)->post(route('work.projects.store'), [
        'name' => 'Roles', 'key' => 'ROLE', 'billing_type' => 'internal', 'lead_employee_id' => $lead->employee_id,
        'member_ids' => [$member->employee_id], 'manager_ids' => [$manager->employee_id],
    ])->assertSessionHasNoErrors()->assertRedirect();

    $project = Project::where('key', 'ROLE')->firstOrFail();
    $this->assertDatabaseHas('project_members', ['project_id' => $project->id, 'employee_id' => $lead->employee_id, 'role' => 'member']);
    $this->assertDatabaseHas('project_members', ['project_id' => $project->id, 'employee_id' => $member->employee_id, 'role' => 'member']);
    $this->assertDatabaseHas('project_members', ['project_id' => $project->id, 'employee_id' => $manager->employee_id, 'role' => 'manager']);
});

test('System Admin must choose a project lead (validation error, not a server error)', function () {
    $admin = upgradeSysAdmin();

    $this->actingAs($admin)->post(route('work.projects.store'), ['name' => 'No lead', 'key' => 'NOLEAD', 'billing_type' => 'internal'])
        ->assertSessionHasErrors('lead_employee_id');

    $this->assertDatabaseCount('projects', 0);
});

// 14
test('stay=true returns to the same page without opening the drawer', function () {
    ['member' => $member, 'project' => $project, 'todo' => $todo] = upgradeFixture();
    $board = route('work.board', $project);

    $this->actingAs($member)->from($board.'?priority=high')
        ->post(route('work.tasks.store'), ['project_id' => $project->id, 'title' => 'Stay here', 'column_id' => $todo->id, 'stay' => true])
        ->assertRedirect($board.'?priority=high');

    $this->assertDatabaseHas('tasks', ['title' => 'Stay here']);
});

test('stay=true from a page with an open drawer drops ?task', function () {
    ['member' => $member, 'project' => $project, 'todo' => $todo] = upgradeFixture();
    $board = route('work.board', $project);

    $response = $this->actingAs($member)->from($board.'?priority=high&task=PULSE-1')
        ->post(route('work.tasks.store'), ['project_id' => $project->id, 'title' => 'Stay drawer', 'column_id' => $todo->id, 'stay' => true]);

    $response->assertRedirect();
    expect($response->headers->get('Location'))->not->toContain('task=');
});

test('without stay the existing filters are kept and task= is added for the new task', function () {
    ['member' => $member, 'project' => $project, 'todo' => $todo] = upgradeFixture();
    $board = route('work.board', $project);

    $this->actingAs($member)->from($board.'?priority=high')
        ->post(route('work.tasks.store'), ['project_id' => $project->id, 'title' => 'Open me', 'column_id' => $todo->id])
        ->assertRedirect($board.'?priority=high&task=PULSE-2');
});

// 15
test('comments: the author edits, another member cannot, and a manager deletes', function () {
    ['member' => $member, 'lead' => $lead, 'project' => $project, 'task' => $task] = upgradeFixture();
    $other = makeUser('employee');
    ProjectMember::create(['project_id' => $project->id, 'employee_id' => $other->employee_id]);
    $manager = upgradeManager($project);

    $this->actingAs($member)->post(route('work.tasks.comments', $task), ['body' => 'First draft'])->assertSessionHasNoErrors();
    $comment = TaskComment::where('task_id', $task->id)->firstOrFail();

    $this->actingAs($member)->patch(route('work.comments.update', $comment), ['body' => 'Edited by author'])->assertSessionHasNoErrors()->assertRedirect();
    $this->assertDatabaseHas('task_comments', ['id' => $comment->id, 'body' => 'Edited by author']);

    $this->actingAs($other)->patch(route('work.comments.update', $comment), ['body' => 'Hijacked'])->assertForbidden();
    $this->assertDatabaseHas('task_comments', ['id' => $comment->id, 'body' => 'Edited by author']);

    $this->actingAs($manager)->delete(route('work.comments.destroy', $comment))->assertRedirect();
    $this->assertDatabaseMissing('task_comments', ['id' => $comment->id]);
});
