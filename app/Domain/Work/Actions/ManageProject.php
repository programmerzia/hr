<?php

namespace App\Domain\Work\Actions;

use App\Domain\Attendance\Actions\SetCurrentTask;
use App\Models\BoardColumn;
use App\Models\Employee;
use App\Models\Label;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Task;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Project settings: fields, members and their role, columns, labels. */
class ManageProject
{
    public function __construct(private SetCurrentTask $setCurrent) {}

    public function update(Project $project, array $data): void
    {
        DB::transaction(function () use ($project, $data) {
            if (($data['billing_type'] ?? null) === 'internal') {
                $data['client_id'] = null;
            }
            $project->update($data);
            if (isset($data['lead_employee_id'])) {
                $this->ensureMember($project, $data['lead_employee_id']);
            }
        });
    }

    /** Assigning or leading brings a person into the project; an existing role is left as it is. */
    public function ensureMember(Project $project, string $employeeId): void
    {
        ProjectMember::query()->insertOrIgnore(['project_id' => $project->id, 'employee_id' => $employeeId, 'role' => 'member']);
    }

    public function addMember(Project $project, string $employeeId, string $role = 'member'): void
    {
        $this->ensureMember($project, $employeeId);
        $this->setRole($project, $employeeId, $role);
    }

    /** project_members has a composite key, so the row is updated by query, not through the model. */
    public function setRole(Project $project, string $employeeId, string $role): void
    {
        ProjectMember::where('project_id', $project->id)->where('employee_id', $employeeId)->update(['role' => $role]);
    }

    /** The lead cannot be removed; the person's tasks in this project become unassigned and their timer on it stops. */
    public function removeMember(Project $project, string $employeeId): bool
    {
        if ($project->lead_employee_id === $employeeId) {
            return false;
        }
        DB::transaction(function () use ($project, $employeeId) {
            ProjectMember::where('project_id', $project->id)->where('employee_id', $employeeId)->delete();
            Task::where('project_id', $project->id)->where('assignee_id', $employeeId)->update(['assignee_id' => null]);
            $employee = Employee::find($employeeId);
            if ($employee?->current_task_id && Task::whereKey($employee->current_task_id)->where('project_id', $project->id)->exists()) {
                ($this->setCurrent)($employee, null);
            }
        });

        return true;
    }

    public function addColumn(Project $project, string $name): BoardColumn
    {
        return BoardColumn::create([
            'project_id' => $project->id,
            'name' => trim($name),
            'position' => (int) BoardColumn::where('project_id', $project->id)->max('position') + 1,
            'is_done' => false,
        ]);
    }

    /** @param array{name?: string, is_done?: bool} $data */
    public function updateColumn(BoardColumn $column, array $data): void
    {
        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
        }
        if (isset($data['is_done']) && (bool) $data['is_done'] !== $column->is_done) {
            $this->requireSameKind($column, 'is_done');
        }
        $column->update($data);
    }

    public function deleteColumn(BoardColumn $column, BoardColumn $target): void
    {
        $this->requireSameKind($column, 'move_to');
        DB::transaction(function () use ($column, $target) {
            $at = (int) Task::where('column_id', $target->id)->max('position') + 1;
            foreach (Task::where('column_id', $column->id)->orderBy('position')->orderBy('number')->pluck('id') as $i => $id) {
                Task::whereKey($id)->update(['column_id' => $target->id, 'position' => $at + $i]);
            }
            $column->delete();
        });
    }

    /** Progress and "open tasks" need at least one open and one done column. */
    private function requireSameKind(BoardColumn $column, string $field): void
    {
        $others = BoardColumn::where('project_id', $column->project_id)->where('id', '!=', $column->id)->where('is_done', $column->is_done)->exists();
        if (! $others) {
            throw ValidationException::withMessages([$field => $column->is_done ? 'Keep at least one done column.' : 'Keep at least one open column.']);
        }
    }

    /** @param list<string> $orderedIds */
    public function reorderColumns(Project $project, array $orderedIds): void
    {
        DB::transaction(function () use ($project, $orderedIds) {
            foreach ($orderedIds as $i => $id) {
                BoardColumn::where('project_id', $project->id)->where('id', $id)->update(['position' => $i]);
            }
        });
    }

    public function addLabel(Project $project, string $name, string $color): Label
    {
        return Label::create(['project_id' => $project->id, 'name' => trim($name), 'color' => $color]);
    }
}
