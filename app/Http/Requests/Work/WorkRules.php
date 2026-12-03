<?php

namespace App\Http\Requests\Work;

use Illuminate\Validation\Rule;

/** Limits shared by the work requests; resources/js/pages/Work/shared.tsx `limits` mirrors them. */
final class WorkRules
{
    public const KEY = '/^[A-Z][A-Z0-9]{1,9}$/';

    public const PRIORITIES = ['low', 'medium', 'high', 'urgent'];

    public const TEXT_MAX = 20000;

    public const ESTIMATE_MAX = 60000; // 1,000 hours

    /** @return list<mixed> Anyone still employed. */
    public static function employee(): array
    {
        return ['uuid', Rule::exists('employees', 'id')->whereIn('status', ['active', 'probation', 'on_leave'])];
    }

    /** @return list<mixed> Shared labels and the project's own. */
    public static function label(string $projectId): array
    {
        return ['uuid', Rule::exists('labels', 'id')->where(fn ($q) => $q->where(fn ($w) => $w->whereNull('project_id')->orWhere('project_id', $projectId)))];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'title.required' => 'Enter a title.',
            'title.max' => 'Keep it to :max characters or fewer.',
            'name.max' => 'Keep the name to :max characters or fewer.',
            'estimate_minutes.*' => 'The estimate must be between 0 and 1,000 hours.',
            'assignee_id.exists' => 'That person no longer works here.',
            'due_on.after_or_equal' => 'The due date cannot be before the start date.',
        ];
    }
}
