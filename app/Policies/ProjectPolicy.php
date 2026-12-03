<?php

namespace App\Policies;

use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;

/**
 * view_company holders, the lead and members with the manager role manage a project (docs/12).
 * Every member works on its tasks. Nobody else sees it.
 */
class ProjectPolicy
{
    private function company(User $user): bool
    {
        return $user->checkPermissionTo('view_company');
    }

    private function role(User $user, Project $project): ?string
    {
        return $user->employee_id === null ? null
            : ProjectMember::where('project_id', $project->id)->where('employee_id', $user->employee_id)->value('role');
    }

    private function leads(User $user, Project $project): bool
    {
        return $user->employee_id !== null && $project->lead_employee_id === $user->employee_id;
    }

    public function view(User $user, Project $project): bool
    {
        return $this->write($user, $project);
    }

    public function create(User $user): bool
    {
        return $user->checkPermissionTo('manage_projects') || $this->company($user);
    }

    public function manage(User $user, Project $project): bool
    {
        return $this->company($user) || $this->leads($user, $project) || $this->role($user, $project) === 'manager';
    }

    public function write(User $user, Project $project): bool
    {
        return $this->company($user) || $this->leads($user, $project) || $this->role($user, $project) !== null;
    }
}
