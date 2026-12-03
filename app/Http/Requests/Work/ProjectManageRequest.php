<?php

namespace App\Http\Requests\Work;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Members, columns and labels: whoever manages the project. */
class ProjectManageRequest extends FormRequest
{
    public function authorize(): bool
    {
        $project = $this->route('project') ?? $this->route('column')?->project;

        return $this->user()->can('manage', $project);
    }

    public function rules(): array
    {
        return match ($this->route()->getName()) {
            'work.projects.members.add' => ['employee_id' => ['required', ...WorkRules::employee()], 'role' => ['sometimes', Rule::in(['manager', 'member'])]],
            'work.projects.members.update' => ['role' => ['required', Rule::in(['manager', 'member'])]],
            'work.columns.update' => ['name' => ['sometimes', 'required', 'string', 'max:60'], 'is_done' => ['sometimes', 'boolean']],
            'work.columns.destroy' => ['move_to' => ['required', 'uuid', Rule::notIn([$this->route('column')->id]),
                Rule::exists('board_columns', 'id')->where('project_id', $this->route('column')->project_id)]],
            'work.projects.labels.store' => [
                'name' => ['required', 'string', 'max:30', Rule::unique('labels', 'name')->where(fn ($q) => $q
                    ->where(fn ($w) => $w->whereNull('project_id')->orWhere('project_id', $this->route('project')->id)))],
                'color' => ['required', Rule::in(['neutral', 'success', 'warning', 'danger', 'info', 'accent'])],
            ],
            'work.projects.columns.reorder' => ['ids' => ['required', 'array'], 'ids.*' => ['string']],
            default => ['name' => ['required', 'string', 'max:60']],
        };
    }

    public function messages(): array
    {
        return ['name.required' => 'Enter a name.', 'name.unique' => 'That label already exists.', 'move_to.*' => 'Choose a column for its tasks.', 'name.max' => 'Keep the name to :max characters or fewer.'];
    }
}
