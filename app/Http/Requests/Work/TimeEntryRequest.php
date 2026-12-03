<?php

namespace App\Http\Requests\Work;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;

/** Log time on a task, or change an own manual entry. */
class TimeEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($entry = $this->route('entry')) {
            return $this->user()->can('update', $entry);
        }
        if (! $this->user()->employee_id) {
            throw new AuthorizationException('The System Admin account has no employee record, so it cannot log time.');
        }

        return $this->user()->can('update', $this->route('task'));
    }

    public function rules(): array
    {
        return [
            'minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'spent_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today', 'after:2000-01-01'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'minutes.*' => 'Enter a time between 1 minute and 24 hours, for example 1h 30m.',
            'spent_on.before_or_equal' => 'The date cannot be in the future.',
            'spent_on.*' => 'Choose a date.',
        ];
    }
}
