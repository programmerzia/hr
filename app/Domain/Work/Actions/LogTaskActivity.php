<?php

namespace App\Domain\Work\Actions;

use App\Models\TaskActivity;
use Illuminate\Support\Str;

class LogTaskActivity
{
    /** `$actorId` is null for the System Admin login, which has no employee record. */
    public function __invoke(string $taskId, ?string $actorId, string $text): void
    {
        TaskActivity::create(['task_id' => $taskId, 'actor_id' => $actorId, 'text' => Str::limit($text, 590), 'at' => now()]);
    }
}
