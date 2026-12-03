<?php

namespace App\Policies;

use App\Models\TaskComment;
use App\Models\User;

/** People edit their own comments (a null author is the System Admin login); project managers may also delete others'. */
class TaskCommentPolicy
{
    public function update(User $user, TaskComment $comment): bool
    {
        return $comment->author_id === $user->employee_id && $user->can('update', $comment->task);
    }

    public function delete(User $user, TaskComment $comment): bool
    {
        return $this->update($user, $comment) || $user->can('manage', $comment->task->project);
    }
}
