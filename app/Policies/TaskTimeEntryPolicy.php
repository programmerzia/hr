<?php

namespace App\Policies;

use App\Models\TaskTimeEntry;
use App\Models\User;

/** Only hand-typed entries can change; timer entries follow attendance. */
class TaskTimeEntryPolicy
{
    public function update(User $user, TaskTimeEntry $entry): bool
    {
        return $entry->source === 'manual' && $user->employee_id !== null && $entry->employee_id === $user->employee_id
            && $user->can('update', $entry->task);
    }

    public function delete(User $user, TaskTimeEntry $entry): bool
    {
        return $entry->source === 'manual' && ($this->update($user, $entry) || $user->can('manage', $entry->task->project));
    }
}
