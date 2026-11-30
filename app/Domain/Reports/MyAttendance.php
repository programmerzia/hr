<?php

namespace App\Domain\Reports;

use App\Domain\Attendance\Services\DayCalculator;
use App\Domain\Attendance\Services\Grading;
use App\Domain\Attendance\Services\Overtime;
use App\Models\AttendanceDay;
use App\Models\AttendancePolicy;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\PayrollPolicy;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * One employee's own attendance over a period (the "My attendance" page and its CSV).
 *
 * It reuses the graded attendance_days fields and the same rules HR's reports use: day codes from AttendanceSheet::code,
 * break/offline from SegmentTotals, overtime through Overtime (approved minutes when the payroll policy needs approval,
 * raw otherwise), late/early only on days that were not regularised. Today's open day is counted up to now with DayCalculator.
 *
 * Weeks follow the company weekend: AttendancePolicy::weekStartsOn() is the first working day after the weekend
 * (Monday for Sat+Sun, Sunday for Fri+Sat). Everything is loaded with a fixed number of queries, whatever the length of the range.
 */
final class MyAttendance
{
    public const MAX_DAYS = 366;

    /** Longest range charted day by day; longer ranges roll up by week, then by month. */
    public const DAILY_MAX_DAYS = 62;

    public const WEEKLY_MAX_DAYS = 190;

    private const STATUS = [
        'P' => 'present', '½' => 'half_day', 'A' => 'absent', 'L' => 'paid_leave', 'U' => 'unpaid_leave', 'H' => 'holiday', 'W' => 'weekend',
    ];

    private const STATUS_LABEL = [
        'present' => 'Present', 'half_day' => 'Half day', 'absent' => 'Absent', 'paid_leave' => 'Paid leave', 'unpaid_leave' => 'Unpaid leave',
        'holiday' => 'Holiday', 'weekend' => 'Weekend', 'working' => 'Working', 'on_break' => 'On break', 'not_in' => 'Not in yet',
    ];

    /**
     * Resolve the query into a concrete period.
     *
     * @param  array{period?:?string,date?:?string,from?:?string,to?:?string}  $q
     * @return array{period:string,from:string,to:string,label:string,days:int,preset:?string,prev:array<string,string>,next:?array<string,string>}
     */
    public static function period(array $q, CarbonInterface $now, int $weekStart): array
    {
        $period = in_array($q['period'] ?? null, ['week', 'month', 'year', 'range'], true) ? $q['period'] : 'week';
        $today = CarbonImmutable::parse($now->toDateString());
        $anchor = ! empty($q['date']) ? CarbonImmutable::parse($q['date']) : $today;
        $weekOf = fn (CarbonImmutable $d) => $d->startOfWeek($weekStart)->startOfDay();

        if ($period === 'range') {
            $from = CarbonImmutable::parse($q['from'] ?? $today->startOfMonth()->toDateString());
            $to = CarbonImmutable::parse($q['to'] ?? $today->toDateString());
            if ($to->lt($from)) {
                [$from, $to] = [$to, $from];
            }
            if ($from->diffInDays($to) >= self::MAX_DAYS) {
                $to = $from->addDays(self::MAX_DAYS - 1);
            }
            $span = (int) $from->diffInDays($to) + 1;
            $label = $from->format('j M Y').' to '.$to->format('j M Y');
            $prev = ['period' => 'range', 'from' => $from->subDays($span)->toDateString(), 'to' => $from->subDay()->toDateString()];
            $next = ['period' => 'range', 'from' => $to->addDay()->toDateString(), 'to' => $to->addDays($span)->toDateString()];
        } else {
            [$from, $to, $label, $prevD, $nextD] = match ($period) {
                'week' => [
                    $weekOf($anchor), $weekOf($anchor)->addDays(6),
                    self::rangeLabel($weekOf($anchor), $weekOf($anchor)->addDays(6)),
                    $weekOf($anchor)->subWeek(), $weekOf($anchor)->addWeek(),
                ],
                'month' => [$anchor->startOfMonth(), $anchor->endOfMonth()->startOfDay(), $anchor->format('F Y'), $anchor->startOfMonth()->subMonth(), $anchor->startOfMonth()->addMonth()],
                'year' => [$anchor->startOfYear(), $anchor->endOfYear()->startOfDay(), $anchor->format('Y'), $anchor->startOfYear()->subYear(), $anchor->startOfYear()->addYear()],
            };
            $prev = ['period' => $period, 'date' => $prevD->toDateString()];
            $next = ['period' => $period, 'date' => $nextD->toDateString()];
        }
        $span = (int) $from->diffInDays($to) + 1;

        // Which quick choice the period is, so the picker can show it.
        $preset = match (true) {
            $period === 'range' => 'range',
            $period === 'week' && $from->equalTo($weekOf($today)) => 'this_week',
            $period === 'week' && $from->equalTo($weekOf($today)->subWeek()) => 'last_week',
            $period === 'month' && $from->equalTo($today->startOfMonth()) => 'this_month',
            $period === 'month' && $from->equalTo($today->startOfMonth()->subMonth()) => 'last_month',
            $period === 'year' && $from->equalTo($today->startOfYear()) => 'this_year',
            default => null,
        };

        return [
            'period' => $period, 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'label' => $label, 'days' => $span,
            'preset' => $preset, 'prev' => $prev,
            // No stepping into a period that starts after today.
            'next' => ($next['period'] === 'range' ? $next['from'] : $next['date']) > $today->toDateString() ? null : $next,
        ];
    }

    /** day, week or month rows for a period. */
    public static function granularity(string $period, int $days): string
    {
        return match (true) {
            $period === 'year' => 'month',
            $period === 'week', $period === 'month', $days <= self::DAILY_MAX_DAYS => 'day',
            $days <= self::WEEKLY_MAX_DAYS => 'week',
            default => 'month',
        };
    }

    /**
     * Days are newest first, up to today only; rows are the week or month rollup (oldest first), empty for day granularity.
     *
     * @return array{days:list<array<string,mixed>>, totals:array<string,mixed>, rows:list<array<string,mixed>>, granularity:string, standard_minutes:int}
     */
    public static function for(Employee $employee, string $from, string $to, string $granularity, ?CarbonInterface $now = null): array
    {
        $now ??= now();
        $tz = config('app.timezone');
        $today = $now->toDateString();
        $weekStart = AttendancePolicy::current()->weekStartsOn();
        $standard = (int) AttendancePolicy::current()->standard_minutes;

        // Employment window and "not in the future" clip the range once; nothing outside is shown or counted.
        $start = max($from, $employee->joined_on?->format('Y-m-d') ?? $from);
        // Before the app tracked anyone (the company's first attendance record) days are not absences.
        $first = AttendanceDay::min('date');
        $start = $first ? max($start, substr((string) $first, 0, 10)) : $start;
        $end = min($to, $today, $employee->exited_on?->format('Y-m-d') ?? $to);

        $out = ['days' => [], 'totals' => self::emptyBucket(), 'rows' => [], 'granularity' => $granularity, 'standard_minutes' => $standard];
        if ($start > $end) {
            return $out;
        }

        $attPolicies = AttendancePolicy::orderBy('effective_from')->get();
        $payPolicies = PayrollPolicy::orderBy('effective_from')->get();
        $attOn = fn (string $d) => $attPolicies->last(fn ($p) => $p->effective_from->format('Y-m-d') <= $d) ?? $attPolicies->first() ?? AttendancePolicy::forDate($d);
        $payOn = fn (string $d) => $payPolicies->last(fn ($p) => $p->effective_from->format('Y-m-d') <= $d) ?? $payPolicies->first() ?? PayrollPolicy::forDate($d);

        $rows = AttendanceDay::where('employee_id', $employee->id)->whereDate('date', '>=', $start)->whereDate('date', '<=', $end)->get()
            ->keyBy(fn ($d) => $d->date->format('Y-m-d'));
        $seg = SegmentTotals::forDays($rows->pluck('id')->all(), $now);
        $holidays = Holiday::whereDate('date', '>=', $start)->whereDate('date', '<=', $end)->get()->mapWithKeys(fn ($h) => [$h->date->format('Y-m-d') => $h->name]);
        $leaves = LeaveRequest::with('leaveType')->where('employee_id', $employee->id)->where('status', 'approved')
            ->whereDate('starts_on', '<=', $end)->whereDate('ends_on', '>=', $start)->get();
        $paidW = AttendanceSheet::leaveWeights($leaves, true);
        $unpaidW = AttendanceSheet::leaveWeights($leaves, false);

        // Today's open day runs to now: the same totals the header chip and My day use.
        $live = null;
        $todayRow = $rows[$today] ?? null;
        if ($todayRow && in_array($todayRow->status, ['working', 'on_break'], true)) {
            $live = DayCalculator::totals($todayRow->segments()->get(), $now, (int) $attOn($today)->lunch_cap_minutes);
        }

        $list = [];
        for ($d = CarbonImmutable::parse($end); $d->toDateString() >= $start; $d = $d->subDay()) {
            $date = $d->toDateString();
            $att = $attOn($date);
            $weekend = in_array($d->dayOfWeek, array_map('intval', $att->weekend_days ?? [5, 6]), true);
            $type = $weekend ? 'weekend' : (isset($holidays[$date]) ? 'holiday' : 'work');
            $r = $rows[$date] ?? null;
            $leave = Grading::leaveFor($leaves, $date);
            $isLive = $live !== null && $date === $today;
            if ($isLive) {
                $r->work_seconds = $live['work_seconds'];
            }

            $code = $isLive
                ? ($type === 'work' ? '~' : ($weekend ? 'W' : 'H'))
                : AttendanceSheet::code($type, $date, $today, $r, $paidW[$date] ?? 0.0, $unpaidW[$date] ?? 0.0);
            $status = $code === '~' ? ($r->status === 'on_break' ? 'on_break' : 'working') : (self::STATUS[$code] ?? ($code === '-' ? 'not_in' : null));
            if ($status === null) {
                continue;
            }

            $s = $isLive
                ? ['break' => $live['break_seconds'], 'offline' => $live['offline_seconds'], 'idle' => $live['idle_seconds']]
                : ($r ? ($seg[$r->id] ?? ['break' => 0, 'offline' => 0, 'idle' => 0]) : ['break' => 0, 'offline' => 0, 'idle' => 0]);
            $work = $r ? (int) $r->work_seconds : 0;
            $reg = (bool) $r?->is_regularized;
            $late = $r && ! $reg ? (int) $r->late_minutes : 0;
            $early = $r && ! $reg ? (int) $r->early_minutes : 0;

            $ot = 0;
            if ($r && $work > 0) {
                $ot = Overtime::needsApproval($date, $payOn($date))
                    ? (int) $r->approved_overtime_minutes
                    : Overtime::raw($r, ['is_weekend' => $type === 'weekend', 'is_holiday' => $type === 'holiday', 'leave_weight' => $leave['weight'], 'leave_paid' => $leave['paid']], $att);
            }

            $notes = [];
            if ($type === 'holiday') {
                $notes[] = $holidays[$date] ?: 'Holiday';
            } elseif ($type === 'weekend') {
                $notes[] = 'Weekend';
            }
            if ($leave['weight'] > 0 && $leave['name']) {
                $notes[] = $leave['name'].($leave['weight'] < 1 ? ' (half day)' : '');
            }
            if ($reg) {
                $notes[] = 'Regularised';
            }

            $list[] = [
                'date' => $date, 'dow' => $d->format('D'), 'type' => $type, 'code' => $code, 'status' => $status, 'status_label' => self::STATUS_LABEL[$status],
                'first_in' => $r?->first_in_at?->timezone($tz)->format('H:i'),
                'last_out' => $isLive ? null : $r?->last_out_at?->timezone($tz)->format('H:i'),
                'work_seconds' => $work, 'break_seconds' => $s['break'], 'offline_seconds' => $s['offline'],
                'overtime_minutes' => $ot, 'late_minutes' => $late, 'early_minutes' => $early,
                'regularized' => $reg, 'leave_weight' => $leave['weight'], 'note' => implode(', ', $notes),
            ];
        }

        $out['days'] = $list;
        $out['totals'] = self::bucket($list, $standard);
        if ($granularity !== 'day') {
            $out['rows'] = self::rollup($list, $granularity, $weekStart, $standard, $start, $end);
        }

        return $out;
    }

    /** Flat daily rows for the CSV: hours as decimals, same figures as the page. @return list<list<mixed>> */
    public static function csvRows(array $days): array
    {
        return array_map(fn ($r) => [
            $r['date'], $r['dow'], $r['status_label'], $r['first_in'] ?? '', $r['last_out'] ?? '',
            Table::hours($r['work_seconds']), Table::hours($r['break_seconds']), Table::hours($r['offline_seconds']),
            Table::hoursFromMinutes($r['overtime_minutes']), $r['late_minutes'], $r['early_minutes'], $r['note'],
        ], array_reverse($days));
    }

    public const CSV_HEAD = ['Date', 'Day', 'Status', 'First in', 'Last out', 'Work h', 'Break h', 'Offline h', 'Overtime h', 'Late min', 'Early min', 'Note'];

    /** @return array<string,mixed> */
    private static function emptyBucket(): array
    {
        return [
            'working_days' => 0, 'present' => 0, 'half' => 0, 'absent' => 0, 'leave_paid' => 0, 'leave_unpaid' => 0, 'worked_days' => 0,
            'work_seconds' => 0, 'break_seconds' => 0, 'offline_seconds' => 0, 'overtime_minutes' => 0,
            'late' => 0, 'late_minutes' => 0, 'early' => 0, 'early_minutes' => 0, 'expected_seconds' => 0,
        ];
    }

    /**
     * Totals of day rows. Working days count present, half, absent and leave days (not weekends or holidays), as AttendanceSummary does;
     * today while still in progress counts as a working day with its hours so far. Expected hours skip full leave days.
     *
     * @param  list<array<string,mixed>>  $days
     * @return array<string,mixed>
     */
    private static function bucket(array $days, int $standard): array
    {
        $t = self::emptyBucket();
        foreach ($days as $d) {
            $t['work_seconds'] += $d['work_seconds'];
            $t['break_seconds'] += $d['break_seconds'];
            $t['offline_seconds'] += $d['offline_seconds'];
            $t['overtime_minutes'] += $d['overtime_minutes'];
            if ($d['work_seconds'] > 0) {
                $t['worked_days']++;
            }
            if ($d['late_minutes'] > 0) {
                $t['late']++;
                $t['late_minutes'] += $d['late_minutes'];
            }
            if ($d['early_minutes'] > 0) {
                $t['early']++;
                $t['early_minutes'] += $d['early_minutes'];
            }
            $inProgress = in_array($d['status'], ['working', 'on_break'], true);
            match ($d['status']) {
                'present' => $t['present']++,
                'half_day' => $t['half']++,
                'absent' => $t['absent']++,
                'paid_leave' => $t['leave_paid']++,
                'unpaid_leave' => $t['leave_unpaid']++,
                default => null,
            };
            if (in_array($d['status'], ['present', 'half_day', 'absent', 'paid_leave', 'unpaid_leave'], true) || $inProgress) {
                $t['working_days']++;
                if (! in_array($d['status'], ['paid_leave', 'unpaid_leave'], true)) {
                    $t['expected_seconds'] += $standard * 60;
                }
            }
        }

        return $t;
    }

    /**
     * @param  list<array<string,mixed>>  $days  newest first
     * @return list<array<string,mixed>> oldest first, one per week or month overlapping the range, clipped to it
     */
    private static function rollup(array $days, string $granularity, int $weekStart, int $standard, string $start, string $end): array
    {
        $groups = [];
        foreach (array_reverse($days) as $d) {
            $c = CarbonImmutable::parse($d['date']);
            $first = $granularity === 'week' ? $c->startOfWeek($weekStart) : $c->startOfMonth();
            $groups[$first->toDateString()][] = $d;
        }
        $rows = [];
        foreach ($groups as $first => $list) {
            $a = CarbonImmutable::parse($first);
            $b = $granularity === 'week' ? $a->addDays(6) : $a->endOfMonth()->startOfDay();
            $from = max($first, $start);
            $to = min($b->toDateString(), $end);
            $rows[] = [
                'key' => $first, 'period' => $granularity, 'date' => $first, 'from' => $from, 'to' => $to,
                'label' => $granularity === 'week' ? self::rangeLabel(CarbonImmutable::parse($from), CarbonImmutable::parse($to)) : $a->format('F Y'),
                'short' => $granularity === 'week' ? CarbonImmutable::parse($from)->format('j M') : $a->format('M'),
                ...self::bucket($list, $standard),
            ];
        }

        return $rows;
    }

    private static function rangeLabel(CarbonImmutable $a, CarbonImmutable $b): string
    {
        return $a->year === $b->year
            ? ($a->month === $b->month ? $a->format('j').' to '.$b->format('j M Y') : $a->format('j M').' to '.$b->format('j M Y'))
            : $a->format('j M Y').' to '.$b->format('j M Y');
    }
}
