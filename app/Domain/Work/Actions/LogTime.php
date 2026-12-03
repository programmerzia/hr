<?php

namespace App\Domain\Work\Actions;

use App\Models\Employee;
use App\Models\Task;
use App\Models\TaskTimeEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Hand-typed task time (source `manual`). It has no attendance segment and counts only towards task and project totals:
 * attendance, overtime, payroll and contractor claims never read it.
 */
class LogTime
{
    private const DAY_LIMIT = 24 * 60;

    public function __construct(private LogTaskActivity $log) {}

    /** @param array{minutes: int, spent_on: string, note?: ?string} $data */
    public function create(Task $task, Employee $employee, array $data): TaskTimeEntry
    {
        return DB::transaction(function () use ($task, $employee, $data) {
            $entry = new TaskTimeEntry(['task_id' => $task->id, 'employee_id' => $employee->id, 'source' => 'manual']);
            $this->fill($entry, $data);
            ($this->log)($task->id, $employee->id, 'logged '.UpdateTask::duration((int) $data['minutes']).' on '.CarbonImmutable::parse($data['spent_on'])->format('j M Y'));

            return $entry;
        });
    }

    /** @param array{minutes: int, spent_on: string, note?: ?string} $data */
    public function update(TaskTimeEntry $entry, array $data): void
    {
        DB::transaction(function () use ($entry, $data) {
            $before = UpdateTask::duration(intdiv($entry->seconds, 60));
            $this->fill($entry, $data);
            ($this->log)($entry->task_id, $entry->employee_id, "changed logged time from {$before} to ".UpdateTask::duration((int) $data['minutes']));
        });
    }

    public function delete(TaskTimeEntry $entry, ?string $actorId): void
    {
        DB::transaction(function () use ($entry, $actorId) {
            $entry->delete();
            $owner = $entry->employee_id === $actorId ? '' : ' of '.(Employee::find($entry->employee_id)?->name ?? 'someone');
            ($this->log)($entry->task_id, $actorId, 'removed '.UpdateTask::duration(intdiv($entry->seconds, 60))." of logged time{$owner}");
        });
    }

    private function fill(TaskTimeEntry $entry, array $data): void
    {
        // Two saves at once must not both pass the day limit.
        Employee::whereKey($entry->employee_id)->lockForUpdate()->first();
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $data['spent_on'], config('app.timezone'));
        $already = (int) TaskTimeEntry::where('employee_id', $entry->employee_id)->where('source', 'manual')
            ->where('started_at', '>=', $day)->where('started_at', '<', $day->addDay())
            ->when($entry->exists, fn ($q) => $q->where('id', '!=', $entry->id))->sum('seconds');
        if (intdiv($already, 60) + (int) $data['minutes'] > self::DAY_LIMIT) {
            throw ValidationException::withMessages(['minutes' => 'That is more than 24 hours of logged time on this day ('.UpdateTask::duration(intdiv($already, 60)).' already logged).']);
        }
        // The entry sits at the start of its day; only the date and the length mean anything.
        $entry->fill([
            'started_at' => $day,
            'ended_at' => $day->addMinutes((int) $data['minutes']),
            'seconds' => (int) $data['minutes'] * 60,
            'note' => trim((string) ($data['note'] ?? '')) ?: null,
        ])->save();
    }
}
