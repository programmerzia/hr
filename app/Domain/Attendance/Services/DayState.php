<?php

namespace App\Domain\Attendance\Services;

use App\Models\AttendanceDay;
use App\Models\AttendancePolicy;
use App\Models\Employee;
use App\Models\TaskTimeEntry;
use App\Models\TimeSegment;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;

/** Shared segment bookkeeping used by the attendance actions (mirrors the mock store's private helpers). */
final class DayState
{
    public static function find(Employee $employee, ?CarbonInterface $at = null): ?AttendanceDay
    {
        return AttendanceDay::where('employee_id', $employee->id)
            ->whereDate('date', ($at ?? now())->toDateString())
            ->first();
    }

    /** Today's row locked for update (call inside a transaction) so concurrent requests serialize. */
    public static function findForUpdate(Employee $employee): ?AttendanceDay
    {
        return AttendanceDay::where('employee_id', $employee->id)
            ->whereDate('date', now()->toDateString())
            ->lockForUpdate()
            ->first();
    }

    /** Finds or creates today's row, locked. A concurrent insert loses on the unique key and re-finds. */
    public static function ensureToday(Employee $employee): AttendanceDay
    {
        if ($day = self::findForUpdate($employee)) {
            return $day;
        }
        try {
            AttendanceDay::create([
                'employee_id' => $employee->id,
                'date' => now()->toDateString(),
                'status' => 'not_started',
            ]);
        } catch (UniqueConstraintViolationException) {
            // another request created it first
        }

        return self::findForUpdate($employee);
    }

    public static function closeOpen(AttendanceDay $day, CarbonInterface $at): void
    {
        TimeSegment::where('attendance_day_id', $day->id)->whereNull('ended_at')->update(['ended_at' => $at]);
    }

    public static function closeEntries(Employee $employee, CarbonInterface $at): void
    {
        TaskTimeEntry::where('employee_id', $employee->id)->whereNull('ended_at')->get()
            ->each(fn (TaskTimeEntry $e) => $e->update([
                'ended_at' => $at,
                'seconds' => max(0, $at->getTimestamp() - $e->started_at->getTimestamp()),
            ]));
    }

    public static function openEntry(Employee $employee, TimeSegment $seg, string $taskId, CarbonInterface $at): void
    {
        TaskTimeEntry::create([
            'time_segment_id' => $seg->id,
            'task_id' => $taskId,
            'employee_id' => $employee->id,
            'source' => 'timer',
            'started_at' => $at,
            'seconds' => 0,
        ]);
    }

    /** Closes whatever is open and opens a work segment (plus a task entry when a task is selected). */
    public static function openWork(Employee $employee, AttendanceDay $day, CarbonInterface $at, ?string $note, array $patch = []): TimeSegment
    {
        self::closeOpen($day, $at);
        $seg = TimeSegment::create([
            'attendance_day_id' => $day->id,
            'type' => 'work',
            'break_category' => null,
            'started_at' => $at,
            'note' => $note,
            'source' => 'login',
        ]);
        if ($employee->current_task_id) {
            self::openEntry($employee, $seg, $employee->current_task_id, $at);
        }
        $day->fill(['status' => 'working', 'last_out_at' => null, 'last_activity_at' => $at, ...$patch]);
        self::rollup($day, $at);

        return $seg;
    }

    public static function leaveWork(Employee $employee, AttendanceDay $day, CarbonInterface $at): void
    {
        self::closeEntries($employee, $at);
        self::closeOpen($day, $at);
    }

    /** Refreshes the cached seconds (break = chosen + idle + offline, as endDay in the mock) and saves. */
    /**
     * Keeps a day's timeline readable: drops closed segments with no length (a beat that resumed work and went quiet
     * again in the same second, a break opened at the very moment the day was closed) and joins back-to-back pieces
     * of the same kind (work split around a beat, offline with the same note). Task time moves to the kept segment.
     */
    public static function tidy(AttendanceDay $day): void
    {
        $prev = null;
        foreach (TimeSegment::where('attendance_day_id', $day->id)->orderBy('started_at')->orderBy('created_at')->get() as $seg) {
            if ($seg->ended_at && $seg->ended_at->getTimestamp() <= $seg->started_at->getTimestamp()) {
                if ($prev) {
                    TaskTimeEntry::where('time_segment_id', $seg->id)->update(['time_segment_id' => $prev->id]);
                }
                $seg->delete();

                continue;
            }
            $joinable = $prev && $prev->ended_at && $prev->ended_at->getTimestamp() === $seg->started_at->getTimestamp()
                && $prev->type === $seg->type && $prev->break_category === $seg->break_category
                && $prev->note === $seg->note && $prev->source === $seg->source
                && ($seg->type === 'work' || $seg->break_category === 'offline');
            if ($joinable) {
                $prev->update(['ended_at' => $seg->ended_at]);
                TaskTimeEntry::where('time_segment_id', $seg->id)->update(['time_segment_id' => $prev->id]);
                $seg->delete();

                continue;
            }
            $prev = $seg;
        }
    }

    public static function rollup(AttendanceDay $day, CarbonInterface $at): void
    {
        $t = DayCalculator::totals($day->segments()->get(), $at, AttendancePolicy::current()->lunch_cap_minutes);
        $day->work_seconds = $t['work_seconds'];
        $day->break_seconds = $t['break_seconds'] + $t['idle_seconds'] + $t['offline_seconds'];
        $day->save();
    }
}
