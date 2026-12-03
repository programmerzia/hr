<?php

namespace App\Http\Requests\Work;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateProjectRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', $this->route('project'));
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(['active', 'paused', 'done'])],
            'lead_employee_id' => ['sometimes', 'required', ...WorkRules::employee()],
            'description' => ['sometimes', 'nullable', 'string', 'max:'.WorkRules::TEXT_MAX],
            'billing_type' => ['sometimes', Rule::in(['internal', 'retainer', 'hourly', 'fixed'])],
            'client_id' => ['sometimes', 'nullable', 'exists:clients,id'],
            'start_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ];
    }

    /** Fields save one at a time, so the checks that span two fields read the other one from the project. */
    public function after(): array
    {
        return [function (Validator $v) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }
            $p = $this->route('project');
            $val = fn (string $k, ?string $now) => $this->has($k) ? $this->input($k) : $now;
            $billing = $val('billing_type', $p->billing_type);
            if ($this->hasAny(['billing_type', 'client_id']) && $billing !== 'internal' && ! $val('client_id', $p->client_id)) {
                $v->errors()->add('client_id', 'Choose a client for billable projects.');
            }
            $start = $val('start_on', $p->start_on?->format('Y-m-d'));
            $due = $val('due_on', $p->due_on?->format('Y-m-d'));
            if ($this->hasAny(['start_on', 'due_on']) && $start && $due && $due < $start) {
                $v->errors()->add($this->has('due_on') ? 'due_on' : 'start_on', 'The due date cannot be before the start date.');
            }
        }];
    }

    public function messages(): array
    {
        return ['name.required' => 'Enter a project name.', ...WorkRules::messages()];
    }
}
