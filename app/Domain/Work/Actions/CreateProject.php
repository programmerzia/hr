<?php

namespace App\Domain\Work\Actions;

use App\Models\BoardColumn;
use App\Models\Project;
use Illuminate\Support\Facades\DB;

class CreateProject
{
    public function __construct(private ManageProject $manage) {}

    public const COLUMNS = [
        ['Backlog', false], ['To do', false], ['In progress', false], ['Review', false], ['Done', true],
    ];

    /** @param array{key:string,name:string,client_id:?string,lead_employee_id:string,billing_type:string,description?:?string,due_on?:?string,member_ids?:list<string>,manager_ids?:list<string>} $data */
    public function __invoke(array $data): Project
    {
        return DB::transaction(function () use ($data) {
            $project = Project::create([
                'key' => $data['key'],
                'name' => trim($data['name']),
                'client_id' => $data['billing_type'] === 'internal' ? null : ($data['client_id'] ?? null),
                'lead_employee_id' => $data['lead_employee_id'],
                'billing_type' => $data['billing_type'],
                'status' => 'active',
                'description' => $data['description'] ?? null,
                'due_on' => $data['due_on'] ?? null,
            ]);
            foreach (self::COLUMNS as $i => [$name, $done]) {
                BoardColumn::create(['project_id' => $project->id, 'name' => $name, 'position' => $i, 'is_done' => $done]);
            }
            $this->manage->ensureMember($project, $project->lead_employee_id);
            foreach ($data['member_ids'] ?? [] as $id) {
                $this->manage->addMember($project, $id);
            }
            foreach ($data['manager_ids'] ?? [] as $id) {
                $this->manage->addMember($project, $id, 'manager');
            }

            return $project;
        });
    }
}
