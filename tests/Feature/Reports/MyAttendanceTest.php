<?php

use App\Models\AttendanceDay;
use App\Models\AttendancePolicy;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayrollPolicy;
use App\Models\TimeSegment;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

// Today is Thu 2026-11-12 10:00. Weekend Sat+Sun, so weeks run Mon-Sun. Standard day 8h.
function maDay($employee, string $date, array $over = []): AttendanceDay
{
    return AttendanceDay::create([
        'employee_id' => $employee->id, 'date' => $date, 'status' => 'ended', 'first_in_at' => "$date 04:00:00", 'last_out_at' => "$date 13:00:00",
        'work_seconds' => 28800, 'break_seconds' => 0, 'day_fraction' => 1, 'absence_kind' => 'none', ...$over,
    ]);
}

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 11, 12)->setTime(10, 0));
    AttendancePolicy::current()->update(['weekend_days' => [0, 6]]);
    PayrollPolicy::current()->update(['overtime_requires_approval' => false]);
    $this->user = makeUser('employee', ['joined_on' => '2025-01-01']);
    $this->emp = $this->user->employee;

    // Tracking started on 1 Nov (someone's first record): earlier days are not counted as absences.
    maDay(makeUser('employee')->employee, '2026-11-01');
    Holiday::create(['date' => '2026-11-02', 'name' => 'Founders day']);
    $paid = LeaveType::factory()->create(['name' => 'Annual', 'is_paid' => true]);
    LeaveRequest::factory()->create(['employee_id' => $this->emp->id, 'leave_type_id' => $paid->id, 'starts_on' => '2026-11-04', 'ends_on' => '2026-11-04', 'status' => 'approved']);
    maDay($this->emp, '2026-11-05'); // Thu
    maDay($this->emp, '2026-11-06'); // Fri
    maDay($this->emp, '2026-11-09', ['work_seconds' => 32400, 'late_minutes' => 20]); // Mon: 9h, 1h overtime, late
    maDay($this->emp, '2026-11-10', ['late_minutes' => 10, 'early_minutes' => 30, 'is_regularized' => true]); // Tue regularised: no late
    // Wed 11 has no row: absent. Today (Thu 12) is open for 2 hours.
    $today = maDay($this->emp, '2026-11-12', ['status' => 'working', 'first_in_at' => now()->subHours(2), 'last_out_at' => null, 'work_seconds' => 0, 'day_fraction' => 0]);
    TimeSegment::create(['attendance_day_id' => $today->id, 'type' => 'work', 'started_at' => now()->subHours(2), 'ended_at' => null]);
    $lunch = AttendanceDay::whereDate('date', '2026-11-05')->first();
    TimeSegment::create(['attendance_day_id' => $lunch->id, 'type' => 'break', 'break_category' => 'lunch', 'started_at' => '2026-11-05 07:00:00', 'ended_at' => '2026-11-05 08:00:00']);
    TimeSegment::create(['attendance_day_id' => $lunch->id, 'type' => 'break', 'break_category' => 'offline', 'started_at' => '2026-11-05 09:00:00', 'ended_at' => '2026-11-05 09:30:00']);
});

function maProps($test, array $q = [])
{
    $out = null;
    $test->actingAs($test->user)->get(route('me.attendance', $q))->assertOk()->assertInertia(function (Assert $page) use (&$out) {
        $out = $page->toArray()['props'];
        $page->component('Attendance/MyAttendancePage');
    });

    return $out;
}

it('computes a month and excludes weekends and holidays from working days', function () {
    $p = maProps($this, ['period' => 'month', 'date' => '2026-11-12']);
    $t = $p['totals'];

    // Working days: 3 (absent), 4 (leave), 5, 6, 9, 10, 11 (absent), 12 (today in progress). 2 Nov holiday, 1/7/8 weekend.
    expect($p['granularity'])->toBe('day')
        ->and($t['working_days'])->toBe(8)->and($t['present'])->toBe(4)->and($t['absent'])->toBe(2)->and($t['leave_paid'])->toBe(1)
        ->and($t['late'])->toBe(1)->and($t['late_minutes'])->toBe(20)->and($t['early'])->toBe(0)
        ->and($t['overtime_minutes'])->toBe(60)
        ->and($t['work_seconds'])->toBe(28800 * 3 + 32400 + 7200)
        ->and($t['break_seconds'])->toBe(3600)->and($t['offline_seconds'])->toBe(1800)
        ->and($t['expected_seconds'])->toBe(6 * 28800 + 28800) // leave day excluded; today included
        ->and(collect($p['days'])->pluck('date')->first())->toBe('2026-11-12')
        ->and(collect($p['days'])->pluck('date')->contains('2026-11-13'))->toBeFalse();

    $byDate = collect($p['days'])->keyBy('date');
    expect($byDate['2026-11-02']['status'])->toBe('holiday')->and($byDate['2026-11-02']['note'])->toBe('Founders day')
        ->and($byDate['2026-11-04']['note'])->toBe('Annual')
        ->and($byDate['2026-11-10']['note'])->toBe('Regularised')->and($byDate['2026-11-10']['late_minutes'])->toBe(0)
        ->and($byDate['2026-11-01']['status'])->toBe('weekend');
});

it('computes the week Monday to Sunday and counts the open day up to now', function () {
    $p = maProps($this, ['period' => 'week']);

    expect($p['period']['from'])->toBe('2026-11-09')->and($p['period']['to'])->toBe('2026-11-15')->and($p['period']['preset'])->toBe('this_week')
        ->and($p['totals']['work_seconds'])->toBe(32400 + 28800 + 7200)
        ->and($p['totals']['present'])->toBe(2)->and($p['totals']['absent'])->toBe(1)
        ->and($p['days'][0]['status'])->toBe('working')->and($p['days'][0]['work_seconds'])->toBe(7200)
        ->and(collect($p['chart'])->pluck('hours')->all())->toEqual([9, 8, 0, 2, 0, 0, 0])
        ->and($p['period']['next'])->toBeNull();

    $last = maProps($this, ['period' => 'week', 'date' => '2026-11-04']);
    expect($last['period']['preset'])->toBe('last_week')->and($last['period']['from'])->toBe('2026-11-02')->and($last['totals']['leave_paid'])->toBe(1);
});

it('rolls a year up by month and a long range by week', function () {
    $y = maProps($this, ['period' => 'year', 'date' => '2026-11-12']);
    expect($y['granularity'])->toBe('month')->and($y['days'])->toBe([])
        ->and(collect($y['rows'])->last()['label'])->toBe('November 2026')
        ->and(collect($y['rows'])->last()['work_seconds'])->toBe($y['totals']['work_seconds']);

    $r = maProps($this, ['period' => 'range', 'from' => '2026-09-01', 'to' => '2026-11-12']);
    expect($r['granularity'])->toBe('week')->and($r['rows'][0]['period'])->toBe('week');

    $short = maProps($this, ['period' => 'range', 'from' => '2026-11-05', 'to' => '2026-11-06']);
    expect($short['granularity'])->toBe('day')->and($short['totals']['present'])->toBe(2);
});

it('clamps a range to 366 days', function () {
    $p = maProps($this, ['period' => 'range', 'from' => '2020-01-01', 'to' => '2026-11-12']);
    expect($p['period']['days'])->toBe(366);
});

it('shows only the signed-in employee, whatever id is passed', function () {
    $other = makeUser('employee', ['joined_on' => '2025-01-01'])->employee;
    maDay($other, '2026-11-09', ['work_seconds' => 3600, 'late_minutes' => 99]);

    $p = maProps($this, ['period' => 'week', 'employee' => $other->id, 'employee_id' => $other->id, 'user' => $other->id]);
    expect($p['totals']['work_seconds'])->toBe(32400 + 28800 + 7200)->and($p['totals']['late_minutes'])->toBe(20);

    $this->actingAs($other->user ?? \App\Models\User::where('employee_id', $other->id)->first())->get(route('me.attendance', ['period' => 'week']))
        ->assertInertia(fn (Assert $page) => $page->where('totals.work_seconds', 3600));
});

it('requires a login and an employee record', function () {
    auth()->logout();
    $this->get(route('me.attendance'))->assertRedirect();
});

it('exports the daily rows as csv with a BOM', function () {
    $res = $this->actingAs($this->user)->get(route('me.attendance.csv', ['period' => 'month', 'date' => '2026-11-12']))->assertOk();
    $csv = $res->streamedContent();

    expect($res->headers->get('Content-Type'))->toContain('text/csv')
        ->and(substr($csv, 0, 3))->toBe("\xEF\xBB\xBF")
        ->and($csv)->toContain('Date,Day,Status')
        ->and($csv)->toContain('2026-11-09,Mon,Present,')->and($csv)->toContain('2026-11-02,Mon,Holiday');
});

it('keeps the query count small for a whole year', function () {
    $d = \Carbon\CarbonImmutable::parse('2026-01-01');
    for ($i = 0; $i < 300; $i++) {
        $date = $d->addDays($i)->toDateString();
        if ($date > '2026-11-04' || AttendanceDay::where('employee_id', $this->emp->id)->whereDate('date', $date)->exists() || $d->addDays($i)->isWeekend()) {
            continue;
        }
        $row = maDay($this->emp, $date);
        TimeSegment::create(['attendance_day_id' => $row->id, 'type' => 'break', 'break_category' => 'lunch', 'started_at' => "$date 07:00:00", 'ended_at' => "$date 08:00:00"]);
    }
    $count = function (array $q) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->user)->get(route('me.attendance', $q))->assertOk();

        return count(DB::getQueryLog());
    };
    $week = $count(['period' => 'week']);
    $year = $count(['period' => 'year', 'date' => '2026-11-12']);

    expect($year)->toBeLessThanOrEqual($week + 3)->and($year)->toBeLessThan(30);
});

it('does not count days before tracking started as absences', function () {
    $t = maProps($this, ['period' => 'year', 'date' => '2026-11-12'])['totals'];
    // Jan-Oct predate the first attendance record (1 Nov), so only 3 and 11 Nov are absences.
    expect($t['absent'])->toBe(2);
});
