<?php

use App\Models\ActivityLogEntry;
use App\Models\AttendanceDay;
use App\Models\BankAccount;
use App\Models\BoardColumn;
use App\Models\Client;
use App\Models\Employee;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoicePayment;
use App\Models\LeaveApproval;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\Project;
use App\Models\RegularizationRequest;
use App\Models\SalaryStructure;
use App\Models\Task;
use App\Models\TaskComment;
use App\Models\TimeSegment;
use App\Models\User;
use App\Support\Access;
use Illuminate\Support\Facades\DB;

const CLEANUP_OPTS = [
    '--remove-employees' => 'VIV-901,VIV-902',
    '--trial-before' => '2026-12-01',
    '--seed-clients' => 'Northwind Logistics,Harbor Health',
    '--seed-projects' => 'Pulse mobile app',
    '--dedupe-projects' => 'Payontime',
];

function cleanupCounts(): array
{
    $out = [];
    foreach (['employees', 'users', 'attendance_days', 'time_segments', 'regularization_requests', 'leave_requests', 'leave_approvals', 'leave_balances',
        'salary_structures', 'bank_accounts', 'payroll_runs', 'payroll_items', 'projects', 'tasks', 'task_comments', 'clients', 'invoices', 'invoice_lines',
        'invoice_payments', 'notifications', 'activity_log_entries', 'model_has_roles'] as $t) {
        $out[$t] = DB::table($t)->count();
    }

    return $out;
}

function cleanupSalary(Employee $e): SalaryStructure
{
    return SalaryStructure::create([
        'employee_id' => $e->id, 'effective_from' => '2024-01-01', 'basic' => 55000, 'house_rent' => 25000, 'medical' => 10000, 'conveyance' => 10000,
        'pf_percent' => 5, 'tax_monthly' => 3000, 'gross' => 100000, 'hourly_rate' => 568,
    ]);
}

function cleanupDay(Employee $e, string $date): AttendanceDay
{
    $d = AttendanceDay::create(['employee_id' => $e->id, 'date' => $date, 'status' => 'ended', 'work_seconds' => 28800]);
    TimeSegment::create(['attendance_day_id' => $d->id, 'type' => 'work', 'started_at' => "{$date} 03:00:00", 'ended_at' => "{$date} 11:00:00"]);

    return $d;
}

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 1)->setTime(10, 0));
    Access::sync();
    $this->real = makeUser('management', ['code' => 'VIV-100']);
    $this->d1 = makeUser('employee', ['code' => 'VIV-901']);
    $this->d2 = makeUser('employee', ['code' => 'VIV-902']);
    $this->leave = LeaveType::factory()->create();

    foreach ([$this->real, $this->d1, $this->d2] as $u) {
        cleanupSalary($u->employee);
        BankAccount::create(['employee_id' => $u->employee_id, 'bank' => 'City', 'account_name' => $u->name, 'account_no' => '1234567890', 'routing_no' => '1', 'branch' => 'Main', 'is_primary' => true]);
        LeaveBalance::create(['employee_id' => $u->employee_id, 'leave_type_id' => $this->leave->id, 'year' => 2026, 'entitled' => 14, 'used' => 0, 'pending' => 0]);
    }

    // Attendance: trial days (all deleted), the cutoff day (kept), and a dummy's day after the cutoff (goes with the dummy).
    $this->trialDay = cleanupDay($this->real->employee, '2026-11-10');
    $this->cutoffDay = cleanupDay($this->real->employee, '2026-12-01');
    cleanupDay($this->d1->employee, '2026-11-10');
    cleanupDay($this->d1->employee, '2026-12-02');
    RegularizationRequest::create(['attendance_day_id' => $this->trialDay->id, 'employee_id' => $this->real->employee_id, 'reason' => 'x', 'kind' => 'absent', 'status' => 'approved', 'decided_by' => $this->d1->employee_id]);

    // Leave: the real person's leave was approved by a dummy; a dummy's own leave was approved by the real person.
    $this->realLeave = LeaveRequest::create(['employee_id' => $this->real->employee_id, 'leave_type_id' => $this->leave->id, 'starts_on' => '2026-12-14', 'ends_on' => '2026-12-14', 'half_day' => 'none', 'days' => 1, 'reason' => 'x', 'status' => 'approved']);
    $this->realApproval = LeaveApproval::create(['leave_request_id' => $this->realLeave->id, 'stage' => 'hr', 'decided_by' => $this->d1->employee_id, 'decision' => 'approved', 'decided_at' => now()]);
    $dummyLeave = LeaveRequest::create(['employee_id' => $this->d2->employee_id, 'leave_type_id' => $this->leave->id, 'starts_on' => '2026-12-15', 'ends_on' => '2026-12-15', 'half_day' => 'none', 'days' => 1, 'reason' => 'x', 'status' => 'approved']);
    LeaveApproval::create(['leave_request_id' => $dummyLeave->id, 'stage' => 'hr', 'decided_by' => $this->real->employee_id, 'decision' => 'approved', 'decided_at' => now()]);

    // Payroll: a draft run (trial, goes) and a paid run (stays) that only the real person is in.
    $this->draft = PayrollRun::create(['year' => 2026, 'month' => 11, 'kind' => 'regular', 'status' => 'draft', 'prepared_by' => $this->d1->employee_id]);
    foreach ([$this->real, $this->d1] as $u) {
        PayrollItem::create(['run_id' => $this->draft->id, 'employee_id' => $u->employee_id, 'salary_structure_id' => SalaryStructure::where('employee_id', $u->employee_id)->value('id')]);
    }
    $this->paid = PayrollRun::create(['year' => 2026, 'month' => 10, 'kind' => 'regular', 'status' => 'paid', 'paid_at' => now(), 'prepared_by' => $this->d2->employee_id]);
    PayrollItem::create(['run_id' => $this->paid->id, 'employee_id' => $this->real->employee_id, 'salary_structure_id' => SalaryStructure::where('employee_id', $this->real->employee_id)->value('id')]);

    // Work: a real project with a task a dummy reported, was assigned and commented on; a seeded project; two Payontime.
    $this->proj = Project::factory()->create(['name' => 'Website', 'lead_employee_id' => $this->real->employee_id]);
    $col = BoardColumn::factory()->create(['project_id' => $this->proj->id]);
    $this->task = Task::factory()->create(['project_id' => $this->proj->id, 'column_id' => $col->id, 'reporter_id' => $this->d1->employee_id, 'assignee_id' => $this->d1->employee_id]);
    TaskComment::create(['task_id' => $this->task->id, 'author_id' => $this->d1->employee_id, 'body' => 'hi']);
    TaskComment::create(['task_id' => $this->task->id, 'author_id' => $this->real->employee_id, 'body' => 'keep me']);

    $this->client = Client::factory()->create(['name' => 'Northwind Logistics']);
    $this->pulse = Project::factory()->create(['name' => 'Pulse mobile app', 'client_id' => $this->client->id, 'lead_employee_id' => $this->real->employee_id]);
    Task::factory()->create(['project_id' => $this->pulse->id, 'reporter_id' => $this->real->employee_id]);
    $this->inv = Invoice::factory()->create(['client_id' => $this->client->id, 'number' => 'VIV-2026-0001']);
    InvoiceLine::create(['invoice_id' => $this->inv->id, 'description' => 'x', 'qty' => 1, 'unit_price' => 10, 'amount' => 10]);
    InvoicePayment::create(['invoice_id' => $this->inv->id, 'paid_on' => '2026-11-20', 'amount' => 10, 'method' => 'bank']);
    $this->realClient = Client::factory()->create(['name' => 'Real Customer']);
    $this->realInv = Invoice::factory()->create(['client_id' => $this->realClient->id, 'number' => 'VIV-2026-0042']);

    $this->usedPayon = Project::factory()->create(['name' => 'Payontime', 'lead_employee_id' => $this->real->employee_id]);
    Task::factory()->create(['project_id' => $this->usedPayon->id, 'reporter_id' => $this->real->employee_id]);
    $this->emptyPayon = Project::factory()->create(['name' => 'Payontime', 'lead_employee_id' => $this->real->employee_id]);

    // Notifications and history.
    foreach ([[$this->d1, '2026-12-02 09:00:00'], [$this->real, '2026-11-15 09:00:00'], [$this->real, '2026-12-01 09:00:00']] as $i => [$u, $at]) {
        DB::table('notifications')->insert(['id' => (string) Str::uuid(), 'type' => 'x', 'notifiable_type' => User::class, 'notifiable_id' => $u->id, 'data' => '{}', 'created_at' => $at, 'updated_at' => $at]);
    }
    foreach ([['settings', 'a', 'policy edit'], ['employee', $this->real->employee_id, 'Onboarded'], ['leave_request', $this->realLeave->id, 'Requested'], ['employee', $this->d1->employee_id, 'Onboarded']] as [$type, $id, $text]) {
        ActivityLogEntry::create(['subject_type' => $type, 'subject_id' => $id, 'actor_id' => $this->d1->employee_id, 'description' => $text, 'created_at' => '2026-11-12 10:00:00']);
    }
});

it('changes nothing on a dry run and describes the work', function () {
    $before = cleanupCounts();
    $this->artisan('app:go-live-cleanup', CLEANUP_OPTS + ['--system-admin' => true])
        ->expectsOutputToContain('DRY RUN')->expectsOutputToContain('VIV-901 ')->assertSuccessful();
    $this->artisan('app:go-live-cleanup', ['--dry-run' => true] + CLEANUP_OPTS)->assertSuccessful();
    expect(cleanupCounts())->toBe($before);
    expect(User::where('role', 'system_admin')->exists())->toBeFalse();
});

it('refuses --force together with --dry-run', function () {
    $this->artisan('app:go-live-cleanup', ['--force' => true, '--dry-run' => true])->assertExitCode(2);
});

it('removes exactly the dummy, trial and seeded data and keeps everything real', function () {
    $this->artisan('app:go-live-cleanup', CLEANUP_OPTS + ['--force' => true])->assertSuccessful();

    // People: both dummies, their logins and everything they owned are gone.
    expect(Employee::whereIn('code', ['VIV-901', 'VIV-902'])->exists())->toBeFalse()
        ->and(User::whereIn('id', [$this->d1->id, $this->d2->id])->exists())->toBeFalse()
        ->and(SalaryStructure::whereIn('employee_id', [$this->d1->employee_id, $this->d2->employee_id])->exists())->toBeFalse()
        ->and(BankAccount::whereIn('employee_id', [$this->d1->employee_id, $this->d2->employee_id])->exists())->toBeFalse()
        ->and(LeaveBalance::whereIn('employee_id', [$this->d1->employee_id, $this->d2->employee_id])->exists())->toBeFalse()
        ->and(DB::table('notifications')->where('notifiable_id', $this->d1->id)->exists())->toBeFalse()
        ->and(DB::table('model_has_roles')->where('model_id', $this->d1->id)->exists())->toBeFalse();

    // The real person is intact; the leave a dummy approved is still approved, with no decider.
    expect(Employee::find($this->real->employee_id))->not->toBeNull()
        ->and(User::find($this->real->id))->not->toBeNull()
        ->and(SalaryStructure::where('employee_id', $this->real->employee_id)->exists())->toBeTrue()
        ->and(LeaveRequest::find($this->realLeave->id)->status)->toBe('approved')
        ->and(LeaveApproval::find($this->realApproval->id))->not->toBeNull()
        ->and(LeaveApproval::find($this->realApproval->id)->decided_by)->toBeNull()
        ->and(LeaveRequest::where('employee_id', $this->d2->employee_id)->exists())->toBeFalse();

    // Trial data: the day before the cutoff is gone, the cutoff day stays, and so does the paid run.
    expect(AttendanceDay::find($this->trialDay->id))->toBeNull()
        ->and(RegularizationRequest::count())->toBe(0)
        ->and(AttendanceDay::find($this->cutoffDay->id))->not->toBeNull()
        ->and(TimeSegment::where('attendance_day_id', $this->cutoffDay->id)->count())->toBe(1)
        ->and(AttendanceDay::count())->toBe(1)
        ->and(PayrollRun::find($this->draft->id))->toBeNull()
        ->and(PayrollItem::where('run_id', $this->draft->id)->exists())->toBeFalse()
        ->and(PayrollRun::find($this->paid->id))->not->toBeNull()
        ->and(PayrollRun::find($this->paid->id)->prepared_by)->toBeNull()
        ->and(PayrollItem::where('run_id', $this->paid->id)->count())->toBe(1)
        ->and(DB::table('notifications')->count())->toBe(1);

    // Activity: settings and the real person's history are kept; the dummy's and trial leave history go.
    expect(ActivityLogEntry::where('subject_type', 'settings')->count())->toBe(1)
        ->and(ActivityLogEntry::where('subject_type', 'employee')->where('subject_id', $this->real->employee_id)->exists())->toBeTrue()
        ->and(ActivityLogEntry::where('subject_id', $this->d1->employee_id)->exists())->toBeFalse()
        ->and(ActivityLogEntry::where('subject_type', 'leave_request')->exists())->toBeFalse();

    // Work: the real task survives, re-pointed and unassigned; seeds and the empty duplicate are gone.
    $task = Task::find($this->task->id);
    expect($task)->not->toBeNull()->and($task->reporter_id)->toBe($this->real->employee_id)->and($task->assignee_id)->toBeNull()
        ->and(TaskComment::where('task_id', $task->id)->pluck('body')->all())->toBe(['keep me'])
        ->and(Project::where('name', 'Pulse mobile app')->exists())->toBeFalse()
        ->and(Task::where('project_id', $this->pulse->id)->exists())->toBeFalse()
        ->and(Client::where('name', 'Northwind Logistics')->exists())->toBeFalse()
        ->and(Invoice::find($this->inv->id))->toBeNull()
        ->and(InvoiceLine::where('invoice_id', $this->inv->id)->exists())->toBeFalse()
        ->and(InvoicePayment::where('invoice_id', $this->inv->id)->exists())->toBeFalse()
        ->and(Client::where('name', 'Real Customer')->exists())->toBeTrue()
        ->and(Invoice::find($this->realInv->id))->not->toBeNull()
        ->and(Project::find($this->usedPayon->id))->not->toBeNull()
        ->and(Project::find($this->emptyPayon->id))->toBeNull()
        ->and(Project::find($this->proj->id))->not->toBeNull();
});

it('is a no-op the second time', function () {
    $this->artisan('app:go-live-cleanup', CLEANUP_OPTS + ['--force' => true])->assertSuccessful();
    $after = cleanupCounts();
    $this->artisan('app:go-live-cleanup', CLEANUP_OPTS + ['--force' => true])->expectsOutputToContain('Nothing to do')->assertSuccessful();
    expect(cleanupCounts())->toBe($after);
});

it('stops and changes nothing when a dummy still sits in a paid payroll run', function () {
    PayrollItem::create(['run_id' => $this->paid->id, 'employee_id' => $this->d2->employee_id, 'salary_structure_id' => SalaryStructure::where('employee_id', $this->d2->employee_id)->value('id')]);
    $before = cleanupCounts();
    $this->artisan('app:go-live-cleanup', CLEANUP_OPTS + ['--force' => true])->expectsOutputToContain('PAID runs')->assertFailed();
    expect(cleanupCounts())->toBe($before);
});

it('stops when a dummy leads a project that stays', function () {
    Project::factory()->create(['name' => 'Orphan', 'lead_employee_id' => $this->d1->employee_id]);
    $before = cleanupCounts();
    $this->artisan('app:go-live-cleanup', CLEANUP_OPTS + ['--force' => true])->expectsOutputToContain('is led by one of them')->assertFailed();
    expect(cleanupCounts())->toBe($before);
});

it('creates the System Admin once with a temporary password and keeps working afterwards', function () {
    $opts = ['--remove-employees' => '', '--trial-before' => '', '--seed-clients' => '', '--seed-projects' => '', '--dedupe-projects' => '', '--system-admin' => true, '--force' => true];
    $this->artisan('app:go-live-cleanup', $opts + ['--admin-email' => 'root@example.test'])->expectsOutputToContain('password')->assertSuccessful();
    $admin = User::where('email', 'root@example.test')->first();
    expect($admin->role)->toBe('system_admin')->and($admin->employee_id)->toBeNull()->and($admin->must_change_password)->toBeTrue()
        ->and($admin->hasRole('system_admin'))->toBeTrue();
    $hash = $admin->password;

    $this->artisan('app:go-live-cleanup', $opts + ['--admin-email' => 'root@example.test'])->assertSuccessful();
    expect(User::where('role', 'system_admin')->count())->toBe(1)->and($admin->fresh()->password)->toBe($hash);

    // Remaining staff and the admin can still open key pages.
    $this->actingAs($this->real->fresh())->get(route('home'))->assertOk();
    $this->actingAs($this->real->fresh())->get(route('people.directory'))->assertOk();
    $this->actingAs($admin->fresh())->post(route('logout'))->assertRedirect();
});

it('will not turn an employee login into the System Admin', function () {
    $this->artisan('app:go-live-cleanup', ['--remove-employees' => '', '--trial-before' => '', '--seed-clients' => '', '--seed-projects' => '', '--dedupe-projects' => '',
        '--system-admin' => true, '--force' => true, '--admin-email' => $this->real->email])->expectsOutputToContain('belongs to an employee')->assertFailed();
    expect($this->real->fresh()->role)->toBe('management');
});
