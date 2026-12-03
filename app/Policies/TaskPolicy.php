<?php

namespace App\Policies;

use App\Models\Task;
use App\Models\User;

class TaskPolicy
{
    public function view(User $user, Task $task): bool
    {
        return $user->can('view', $task->project);
    }

    public function update(User $user, Task $task): bool
    {
        return $user->can('write', $task->project);
    }

    /** Managers of the project, and the person who created the task while they still belong to the project. */
    public function delete(User $user, Task $task): bool
    {
        return $user->can('manage', $task->project)
            || ($user->employee_id !== null && $task->reporter_id === $user->employee_id && $this->update($user, $task));
    }
}
