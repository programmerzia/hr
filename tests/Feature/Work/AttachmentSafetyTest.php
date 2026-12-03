<?php

use App\Models\Attachment;
use App\Models\BoardColumn;
use App\Models\Project;
use App\Models\Task;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

test('uploaded files open in the tab only when they cannot run script', function (string $name, string $mime, string $disposition, string $type) {
    Storage::fake('local');
    $lead = makeUser('team_lead');
    $project = Project::factory()->create(['key' => 'SAFE', 'lead_employee_id' => $lead->employee_id]);
    $column = BoardColumn::factory()->create(['project_id' => $project->id, 'position' => 0]);
    $task = Task::factory()->create(['project_id' => $project->id, 'number' => 1, 'column_id' => $column->id, 'reporter_id' => $lead->employee_id, 'assignee_id' => null]);

    $this->actingAs($lead)->post(route('work.tasks.attachments', $task), ['file' => UploadedFile::fake()->create($name, 2, $mime)])->assertRedirect();

    $res = $this->get(route('work.attachments.download', Attachment::firstOrFail()))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($res->headers->get('Content-Disposition'))->toStartWith($disposition)
        ->and($res->headers->get('Content-Type'))->toStartWith($type);
})->with([
    'html' => ['page.html', 'text/html', 'attachment', 'application/octet-stream'],
    'svg' => ['logo.svg', 'image/svg+xml', 'attachment', 'application/octet-stream'],
    'png' => ['shot.png', 'image/png', 'inline', 'image/png'],
    'Bangla name with percent' => ['হিসাব 50%.pdf', 'application/pdf', 'inline', 'application/pdf'],
]);
