<?php

namespace App\Http\Requests\Work;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** One change applied to several tasks of one project. */
class BulkTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('write', $this->route('project'));
    }

    public function rules(): array
    {
        $projectId = $this->route('project')->id;

        return [
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['uuid', 'distinct', Rule::exists('tasks', 'id')->where('project_id', $projectId)],
            'column_id' => ['sometimes', 'uuid', Rule::exists('board_columns', 'id')->where('project_id', $projectId)],
            'assignee_id' => ['sometimes', 'nullable', ...WorkRules::employee()],
            'priority' => ['sometimes', Rule::in(WorkRules::PRIORITIES)],
            'due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ];
    }

    public function messages(): array
    {
        return ['ids.*' => 'Some of these tasks no longer exist. Reload the page.', ...WorkRules::messages()];
    }
}
