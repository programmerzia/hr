<?php

use App\Domain\Attendance\Actions\CloseDay;
use App\Models\AttendanceDay;
use App\Models\Employee;
use App\Models\User;
use App\Support\Access;
use App\Support\Nav;
use Inertia\Testing\AssertableInertia as Assert;

function sysAdmin(): User
{
    Access::sync();

    return User::factory()->systemAdmin()->create()->fresh();
}

it('holds every permission through the system_admin role and has no employee', function () {
    $admin = sysAdmin();
    expect($admin->employee_id)->toBeNull()
        ->and($admin->isSystem())->toBeTrue()
        ->and($admin->getAllPermissions()->pluck('name')->sort()->values()->all())->toEqual(collect(Access::names())->sort()->values()->all());
});

it('opens the management pages without an employee record', function (string $route) {
    makeUser('employee');
    $this->actingAs(sysAdmin())->get(route($route))->assertOk();
})->with([
    'home', 'inbox', 'people.directory', 'people.onboard', 'payroll.runs', 'reports.index', 'settings', 'settings.access.index',
    'settings.attendance.index', 'settings.audit-log.index', 'settings.holidays.index', 'settings.leave-types.index', 'settings.payroll.index',
    'billing.clients', 'billing.invoices', 'work.projects', 'attendance.team', 'attendance.team.history', 'attendance.regularizations',
    'chat', 'leave.approvals', 'leave.calendar', 'team.sheet', 'leave.policy', 'billing.claims', 'account.password',
]);

it('shares auth without an employee and offers management items only in the nav', function () {
    $admin = sysAdmin();
    $this->actingAs($admin)->get(route('home'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('auth.employee', null)->where('auth.role', 'system_admin')->where('auth.user.name', 'System Admin'));
    $ids = collect(Nav::for($admin))->flatMap(fn ($g) => array_column($g['items'], 'id'))->all();
    expect($ids)->toContain('people', 'payroll', 'reports', 'settings')
        ->and($ids)->not->toContain('my-day', 'my-attendance', 'leave', 'payslips', 'my-claims');
});

it('keeps self-service routes from erroring for a login with no employee', function (string $route) {
    $res = $this->actingAs(sysAdmin())->get(route($route));
    expect($res->status())->toBeLessThan(500);
})->with(['attendance.my-day', 'me.attendance', 'leave.mine', 'payroll.mine', 'work.my-tasks', 'me.statement', 'chat']);

it('never gets attendance rows from the nightly close and stays out of staff lists', function () {
    $staff = makeUser('hr', ['joined_on' => '2026-01-01']);
    $admin = sysAdmin();
    app(CloseDay::class)('2026-11-10');
    expect(AttendanceDay::count())->toBe(1)->and(AttendanceDay::where('employee_id', $staff->employee_id)->count())->toBe(1);

    $this->actingAs($staff)->get(route('people.directory'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('employees', fn ($rows) => collect($rows)->doesntContain(fn ($r) => ($r['name'] ?? null) === 'System Admin')));
    expect(Employee::where('email', $admin->email)->exists())->toBeFalse();
});

it('is not picked as a leave approver or notification recipient', function () {
    $staff = makeUser('employee');
    $admin = sysAdmin();
    $r = new App\Models\LeaveRequest(['employee_id' => $staff->employee_id]);
    expect(App\Domain\Leave\Services\LeaveNotifier::hrDeciders($r)->pluck('id'))->not->toContain($admin->id)
        ->and(App\Domain\Attendance\Services\Scope::deciders($staff->employee)->pluck('id'))->not->toContain($admin->id);
});

it('cannot be handed to an employee as a role', function () {
    $hr = makeUser('management');
    $emp = makeUser('employee');
    $this->actingAs($hr)->patch(route('people.role', $emp->employee_id), ['role' => 'system_admin'])->assertSessionHasErrors('role');
    expect($emp->fresh()->role)->toBe('employee');
});

it('signs in without starting a day and is sent to change its temporary password', function () {
    Access::sync();
    $admin = User::factory()->systemAdmin()->create(['email' => 'admin@example.test', 'password' => 'Secret-123456', 'must_change_password' => true]);
    $this->post(route('login.store'), ['email' => 'admin@example.test', 'password' => 'Secret-123456'])->assertRedirect();
    $this->assertAuthenticatedAs($admin);
    expect(AttendanceDay::count())->toBe(0);
    $this->get(route('home'))->assertRedirect(route('account.password'));
    $this->get(route('account.password'))->assertOk();
});

it('is absent from payroll drafts and reports, can read a run but not act on it', function () {
    $this->travelTo(now()->setDate(2026, 11, 12)->setTime(10, 0));
    $hr = makeUser('hr');
    App\Models\SalaryStructure::create([
        'employee_id' => $hr->employee_id, 'effective_from' => '2024-01-01', 'basic' => 55000, 'house_rent' => 25000,
        'medical' => 10000, 'conveyance' => 10000, 'pf_percent' => 5, 'tax_monthly' => 3000, 'gross' => 100000, 'hourly_rate' => 568,
    ]);
    $admin = sysAdmin();
    $run = app(App\Domain\Payroll\Actions\DraftRun::class)(2026, 11, $hr->employee);
    expect(App\Models\PayrollItem::where('run_id', $run->id)->pluck('employee_id')->all())->toBe([$hr->employee_id]);

    $this->actingAs($admin)->get(route('payroll.runs.show', $run))->assertOk();
    $this->actingAs($admin)->post(route('payroll.runs.submit', $run))->assertForbidden();
    $this->actingAs($admin)->get(route('reports.index'))->assertOk();
});

it('can change its own password', function () {
    $admin = User::factory()->systemAdmin()->create(['password' => 'Secret-123456', 'must_change_password' => true]);
    Access::sync();
    $this->actingAs($admin)->post(route('account.password.update'), ['current' => 'Secret-123456', 'next' => 'Another-Pass-987'])->assertRedirect();
    expect($admin->fresh()->must_change_password)->toBeFalse();
});
