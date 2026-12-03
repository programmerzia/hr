<?php

namespace App\Http\Requests\Work;

use App\Models\Project;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', Project::class);
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['key' => strtoupper(trim((string) $this->input('key')))]);
        // Without company-wide access a person can only lead their own projects.
        if (! $this->user()->checkPermissionTo('view_company')) {
            $this->merge(['lead_employee_id' => $this->user()->employee_id]);
        }
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'key' => ['required', 'regex:'.WorkRules::KEY, 'unique:projects,key'],
            'billing_type' => ['required', Rule::in(['internal', 'retainer', 'hourly', 'fixed'])],
            'client_id' => ['nullable', 'required_unless:billing_type,internal', 'exists:clients,id'],
            'lead_employee_id' => ['required', ...WorkRules::employee()],
            'description' => ['nullable', 'string', 'max:'.WorkRules::TEXT_MAX],
            'due_on' => ['nullable', 'date_format:Y-m-d'],
            'member_ids' => ['nullable', 'array'],
            'member_ids.*' => WorkRules::employee(),
            'manager_ids' => ['nullable', 'array'],
            'manager_ids.*' => WorkRules::employee(),
        ];
    }

    public function messages(): array
    {
        return [
            ...WorkRules::messages(),
            'lead_employee_id.required' => 'Choose a project lead.',
            'name.required' => 'Enter a project name.',
            'key.regex' => 'Use 2 to 10 letters or digits, starting with a letter.',
            'key.required' => 'Use 2 to 10 letters or digits, starting with a letter.',
            'key.unique' => 'That key is already used.',
            'client_id.required_unless' => 'Choose a client for billable projects.',
        ];
    }
}
