<?php

namespace App\Http\Requests\Work;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('task'));
    }

    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'required', 'string', 'max:200'],
            'body_md' => ['sometimes', 'nullable', 'string', 'max:'.WorkRules::TEXT_MAX],
            'priority' => ['sometimes', Rule::in(WorkRules::PRIORITIES)],
            'assignee_id' => ['sometimes', 'nullable', ...WorkRules::employee()],
            'estimate_minutes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.WorkRules::ESTIMATE_MAX],
            'due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'label_ids' => ['sometimes', 'array'],
            'label_ids.*' => WorkRules::label($this->route('task')->project_id),
        ];
    }

    public function messages(): array
    {
        return WorkRules::messages();
    }
}
