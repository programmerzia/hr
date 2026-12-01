<?php

namespace App\Domain\Maintenance;

use App\Models\User;
use App\Support\Access;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * One-time removal of dummy people, trial data and seeded demo clients/projects before go-live.
 *
 * run() executes every step inside one transaction and either commits it or rolls it back (dry run), so the dry-run
 * report is exactly what a real run does. Files on disk are only removed after a commit. A step that meets rows it
 * cannot satisfy (a paid payroll item of a person being removed, a surviving project led by them, ...) raises
 * CleanupBlocked and nothing is changed.
 */
final class GoLiveCleanup
{
    /** Every FK that points at employees or users, and the step that satisfies it. Anything else found in the schema aborts. */
    private const HANDLED_FKS = [
        'activity_log_entries.actor_id', 'attendance_days.employee_id', 'bank_accounts.employee_id', 'contractor_claims.verified_by',
        'contractor_claims.employee_id', 'contractor_claims.approved_by', 'conversation_members.employee_id', 'employee_assets.employee_id',
        'employee_documents.employee_id', 'leave_approvals.decided_by', 'leave_balances.employee_id', 'leave_requests.cancelled_by',
        'leave_requests.employee_id', 'leave_requests.ended_early_by', 'messages.author_id', 'onboarding_checklist_items.employee_id',
        'password_reset_requests.decided_by', 'payroll_adjustments.deleted_by', 'payroll_adjustments.created_by', 'payroll_items.employee_id',
        'payroll_items.variance_ack_by', 'payroll_runs.submitted_by', 'payroll_runs.approved_by', 'payroll_runs.employee_id',
        'payroll_runs.paid_by', 'payroll_runs.prepared_by', 'payroll_runs.reopened_by', 'pf_ledger.employee_id', 'project_members.employee_id',
        'projects.lead_employee_id', 'regularization_requests.decided_by', 'regularization_requests.employee_id', 'salary_structures.employee_id',
        'task_activity.actor_id', 'task_comments.author_id', 'task_time_entries.employee_id', 'tasks.assignee_id', 'tasks.reporter_id',
        'team_members.employee_id', 'teams.lead_employee_id', 'users.employee_id', 'heartbeat_ticks.user_id', 'password_reset_requests.user_id',
    ];

    /** Columns that hold "who did it" and are nullable: surviving rows keep their data and lose the pointer. */
    private const NULLABLE_POINTERS = [
        ['contractor_claims', 'verified_by'], ['contractor_claims', 'approved_by'], ['leave_approvals', 'decided_by'],
        ['leave_requests', 'cancelled_by'], ['leave_requests', 'ended_early_by'], ['password_reset_requests', 'decided_by'],
        ['payroll_adjustments', 'deleted_by'], ['payroll_items', 'variance_ack_by'], ['payroll_runs', 'submitted_by'],
        ['payroll_runs', 'approved_by'], ['payroll_runs', 'paid_by'], ['payroll_runs', 'prepared_by'], ['payroll_runs', 'reopened_by'],
        ['payroll_runs', 'employee_id'], ['regularization_requests', 'decided_by'], ['teams', 'lead_employee_id'], ['tasks', 'assignee_id'],
        ['activity_log_entries', 'actor_id'],
    ];

    /** @var list<array{section:string,verb:string,table:string,count:int,detail:string}> */
    private array $lines = [];

    /** @var list<string> */
    private array $files = [];

    private ?string $generatedPassword = null;

    /** @param array<string, mixed> $o */
    public function __construct(private array $o) {}

    /** @return array{lines:list<array{section:string,verb:string,table:string,count:int,detail:string}>,password:?string,changed:int} */
    public function run(bool $commit): array
    {
        $this->assertSchemaCovered();
        $this->files = [];
        $this->lines = [];
        $this->generatedPassword = null;
        DB::beginTransaction();
        try {
            $this->trial();
            $this->seed();
            $this->duplicateProjects();
            $this->employees();
            $this->systemAdmin();
            $commit ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            Access::flush();
            throw $e;
        }
        Access::flush();
        if ($commit) {
            foreach (array_unique($this->files) as $path) {
                foreach (['local', 'public'] as $disk) {
                    Storage::disk($disk)->delete($path);
                }
            }
        }

        return [
            'lines' => $this->lines,
            'password' => $commit ? $this->generatedPassword : null,
            'changed' => (int) array_sum(array_map(fn ($l) => in_array($l['verb'], ['delete', 'update', 'create'], true) ? $l['count'] : 0, $this->lines)),
        ];
    }

    // ---------------------------------------------------------------- trial data

    private function trial(): void
    {
        $cut = $this->o['trial_before'] ?? null;
        if (! $cut) {
            return;
        }
        $day = CarbonImmutable::parse($cut, config('app.timezone'))->startOfDay();
        $date = $day->toDateString();
        $at = $day->format('Y-m-d H:i:s');
        $s = "Trial data before {$date}";
        $before = fn (Builder $q) => $q->select('id')->from('attendance_days')->where('date', '<', $date);

        $this->del($s, 'task_time_entries', DB::table('task_time_entries')->whereIn('time_segment_id', fn ($q) => $q->select('id')->from('time_segments')->whereIn('attendance_day_id', $before)));
        $this->del($s, 'regularization_requests', DB::table('regularization_requests')->whereIn('attendance_day_id', $before));
        $this->del($s, 'time_segments', DB::table('time_segments')->whereIn('attendance_day_id', $before));
        $this->del($s, 'attendance_days', DB::table('attendance_days')->where('date', '<', $date));
        $this->del($s, 'heartbeat_ticks', DB::table('heartbeat_ticks')->where('minute', '<', $at), 'minute');
        $this->del($s, 'server_ticks', DB::table('server_ticks')->where('minute', '<', $at), 'minute');

        $unpaid = fn ($q) => $q->select('id')->from('payroll_runs')->where('status', '!=', 'paid');
        $runs = DB::table('payroll_runs')->where('status', '!=', 'paid');
        $runLabels = (clone $runs)->get()->map(fn ($r) => sprintf('%d-%02d %s %s', $r->year, $r->month, $r->kind, $r->status))->all();
        $runIds = (clone $runs)->pluck('id')->all();
        $items = fn ($q) => $q->select('id')->from('payroll_items')->whereIn('run_id', $unpaid);
        $this->del($s, 'pf_ledger', DB::table('pf_ledger')->whereIn('run_id', $unpaid));
        $this->del($s, 'payroll_adjustments', DB::table('payroll_adjustments')->whereIn('item_id', $items));
        $this->del($s, 'payroll_items', DB::table('payroll_items')->whereIn('run_id', $unpaid));
        $this->del($s, 'activity_log_entries (payroll_run logs)', DB::table('activity_log_entries')->where('subject_type', 'payroll_run')->whereIn('subject_id', $runIds ?: ['-']));
        $this->del($s, 'payroll_runs (not paid)', $runs, detail: $runLabels);
        $paid = DB::table('payroll_runs')->where('status', 'paid')->count();
        $this->note($s, 'payroll_runs (paid)', $paid, 'kept');

        $this->del($s, 'notifications', DB::table('notifications')->where('created_at', '<', $at));

        $keep = $this->list($this->o['keep_activity'] ?? '');
        $old = fn () => DB::table('activity_log_entries')->where('created_at', '<', $at);
        $this->del($s, 'activity_log_entries', $old()->whereNotIn('subject_type', $keep ?: ['-']));
        foreach ($old()->whereIn('subject_type', $keep ?: ['-'])->selectRaw('subject_type, count(*) as c')->groupBy('subject_type')->get() as $k) {
            $this->note($s, 'activity_log_entries', (int) $k->c, "kept, subject {$k->subject_type}");
        }
    }

    // ---------------------------------------------------------------- seeded clients and projects

    private function seed(): void
    {
        $s = 'Seeded demo data';
        $projectNames = $this->list($this->o['seed_projects'] ?? '');
        $clientNames = $this->list($this->o['seed_clients'] ?? '');

        $clients = DB::table('clients')->whereIn('name', $clientNames ?: ['-'])->get();
        $ids = $clients->pluck('id')->all();
        $invoices = DB::table('invoices')->whereIn('client_id', $ids ?: ['-'])->get();
        foreach ($invoices as $i) {
            if (! preg_match('/^(VIV-2026-000[1-5]|DRAFT-.+)$/', $i->number)) {
                $this->note($s, 'invoices', 1, "WARNING {$i->number} ({$i->status}) is not a seeder invoice number but belongs to a seeded client and is deleted with it");
            }
        }
        $invIds = $invoices->pluck('id')->all();
        $this->del($s, 'invoice_lines', DB::table('invoice_lines')->whereIn('invoice_id', $invIds ?: ['-']));
        $this->del($s, 'invoice_payments', DB::table('invoice_payments')->whereIn('invoice_id', $invIds ?: ['-']));
        $this->del($s, 'activity_log_entries (invoice logs)', DB::table('activity_log_entries')->where('subject_type', 'invoice')->whereIn('subject_id', $invIds ?: ['-']));
        $this->del($s, 'invoices', DB::table('invoices')->whereIn('client_id', $ids ?: ['-']), 'number');
        $this->deleteProjects($s, DB::table('projects')->whereIn('name', $projectNames ?: ['-'])->pluck('id')->all(), DB::table('projects')->whereIn('name', $projectNames ?: ['-'])->pluck('name')->all());

        // Projects of other names that point at these clients keep existing and just lose the client.
        $this->update($s, 'projects.client_id', DB::table('projects')->whereIn('client_id', $ids ?: ['-']), ['client_id' => null], 'surviving projects lose the client link');
        $this->del($s, 'clients', DB::table('clients')->whereIn('id', $ids), 'name');
    }

    /** Same-named projects where all but the used ones are empty (no tasks, members or time). */
    private function duplicateProjects(): void
    {
        $s = 'Duplicate projects';
        foreach ($this->list($this->o['dedupe_projects'] ?? '') as $name) {
            $same = DB::table('projects')->where('name', $name)->get();
            if ($same->count() < 2) {
                continue;
            }
            $empty = $same->filter(fn ($p) => ! DB::table('tasks')->where('project_id', $p->id)->exists()
                && ! DB::table('project_members')->where('project_id', $p->id)->exists()
                && ! DB::table('task_time_entries')->whereIn('task_id', fn ($q) => $q->select('id')->from('tasks')->where('project_id', $p->id))->exists());
            if ($empty->count() === $same->count()) {
                $this->note($s, 'projects', $same->count(), "all {$same->count()} projects named {$name} are empty; none deleted, decide by hand");

                continue;
            }
            $this->deleteProjects($s, $empty->pluck('id')->all(), $empty->map(fn ($p) => "{$name} ({$p->key}, {$p->id})")->all());
        }
    }

    /** @param list<string> $ids @param list<string> $names */
    private function deleteProjects(string $s, array $ids, array $names): void
    {
        if ($ids === []) {
            return;
        }
        $tasks = fn ($q) => $q->select('id')->from('tasks')->whereIn('project_id', $ids);
        $comments = fn ($q) => $q->select('id')->from('task_comments')->whereIn('task_id', $tasks);
        foreach (DB::table('attachments')->where(fn ($w) => $w->where('attachable_type', 'task')->whereIn('attachable_id', $tasks)
            ->orWhere(fn ($x) => $x->where('attachable_type', 'task_comment')->whereIn('attachable_id', $comments)))->pluck('path') as $p) {
            $this->files[] = $p;
        }
        $this->del($s, 'attachments', DB::table('attachments')->where(fn ($w) => $w->where('attachable_type', 'task')->whereIn('attachable_id', $tasks)
            ->orWhere(fn ($x) => $x->where('attachable_type', 'task_comment')->whereIn('attachable_id', $comments))), 'name');
        $this->del($s, 'task_time_entries', DB::table('task_time_entries')->whereIn('task_id', $tasks));
        $this->del($s, 'task_comments', DB::table('task_comments')->whereIn('task_id', $tasks));
        $this->del($s, 'task_activity', DB::table('task_activity')->whereIn('task_id', $tasks));
        $this->del($s, 'subtasks', DB::table('subtasks')->whereIn('task_id', $tasks), 'title');
        $this->del($s, 'task_labels', DB::table('task_labels')->whereIn('task_id', $tasks), 'task_id');
        $this->del($s, 'tasks', DB::table('tasks')->whereIn('project_id', $ids), 'title');
        $this->del($s, 'labels', DB::table('labels')->whereIn('project_id', $ids), 'name');
        $this->del($s, 'board_columns', DB::table('board_columns')->whereIn('project_id', $ids), 'name');
        $this->del($s, 'project_members', DB::table('project_members')->whereIn('project_id', $ids), 'employee_id');
        $this->del($s, 'conversations (project chat)', DB::table('conversations')->whereIn('project_id', $ids), 'name');
        $this->update($s, 'invoices.project_id', DB::table('invoices')->whereIn('project_id', $ids), ['project_id' => null], 'invoices of other clients keep existing, project link cleared');
        $this->del($s, 'projects', DB::table('projects')->whereIn('id', $ids), 'name', detail: $names);
    }

    // ---------------------------------------------------------------- dummy people

    private function employees(): void
    {
        $codes = $this->list($this->o['remove_employees'] ?? '');
        if ($codes === []) {
            return;
        }
        $s = 'Dummy employees';
        $emps = DB::table('employees')->whereIn('code', $codes)->get();
        foreach (array_diff($codes, $emps->pluck('code')->all()) as $gone) {
            $this->note($s, 'employees', 0, "{$gone} not found (already removed)");
        }
        if ($emps->isEmpty()) {
            return;
        }
        $E = $emps->pluck('id')->all();
        $users = DB::table('users')->where(fn ($w) => $w->whereIn('employee_id', $E)->orWhereIn('id', $emps->pluck('user_id')->filter()->all()))->get();
        $U = $users->pluck('id')->all();
        $this->blockers($E, $U);

        $paidRuns = fn ($q) => $q->select('id')->from('payroll_runs')->where('status', 'paid');
        $days = fn ($q) => $q->select('id')->from('attendance_days')->whereIn('employee_id', $E);
        $reqIds = DB::table('leave_requests')->whereIn('employee_id', $E)->pluck('id')->all();
        $claimIds = DB::table('contractor_claims')->whereIn('employee_id', $E)->pluck('id')->all();
        $items = DB::table('payroll_items')->whereIn('employee_id', $E)->pluck('id')->all();

        // Work.
        $this->del($s, 'task_time_entries', DB::table('task_time_entries')->whereIn('employee_id', $E));
        $this->update($s, 'tasks.reporter_id', DB::table('tasks')->whereIn('reporter_id', $E),
            ['reporter_id' => DB::raw('(select lead_employee_id from projects where projects.id = tasks.project_id)')], 'tasks they reported move to the project lead');
        $this->update($s, 'tasks.assignee_id', DB::table('tasks')->whereIn('assignee_id', $E), ['assignee_id' => null], 'unassigned, tasks kept');
        $comments = fn ($q) => $q->select('id')->from('task_comments')->whereIn('author_id', $E);
        foreach (DB::table('attachments')->where('attachable_type', 'task_comment')->whereIn('attachable_id', $comments)->pluck('path') as $p) {
            $this->files[] = $p;
        }
        $this->del($s, 'attachments (their comments)', DB::table('attachments')->where('attachable_type', 'task_comment')->whereIn('attachable_id', $comments), 'name');
        $this->del($s, 'task_comments', DB::table('task_comments')->whereIn('author_id', $E), 'body');
        $this->del($s, 'task_activity', DB::table('task_activity')->whereIn('actor_id', $E), 'text');
        $this->del($s, 'project_members', DB::table('project_members')->whereIn('employee_id', $E), 'project_id');
        $this->del($s, 'onboarding_checklist_items', DB::table('onboarding_checklist_items')->whereIn('employee_id', $E), 'label');
        $this->del($s, 'team_members', DB::table('team_members')->whereIn('employee_id', $E), 'team_id');

        // Chat.
        $this->del($s, 'messages', DB::table('messages')->whereIn('author_id', $E), 'body');
        $this->del($s, 'conversation_members', DB::table('conversation_members')->whereIn('employee_id', $E), 'conversation_id');
        $left = fn ($q) => $q->select('conversation_id')->from('conversation_members');
        $this->del($s, 'conversations (left empty)', DB::table('conversations')->where(fn ($w) => $w
            ->where(fn ($x) => $x->where('type', 'dm')->whereNotIn('id', fn ($q) => $q->select('conversation_id')->from('conversation_members')->groupBy('conversation_id')->havingRaw('count(*) >= 2')))
            ->orWhere(fn ($x) => $x->where('type', 'group')->whereNotIn('id', $left))), 'id');

        // Attendance.
        $this->del($s, 'task_time_entries (their days)', DB::table('task_time_entries')->whereIn('time_segment_id', fn ($q) => $q->select('id')->from('time_segments')->whereIn('attendance_day_id', $days)));
        $this->del($s, 'regularization_requests', DB::table('regularization_requests')->where(fn ($w) => $w->whereIn('employee_id', $E)->orWhereIn('attendance_day_id', $days)));
        $this->del($s, 'time_segments', DB::table('time_segments')->whereIn('attendance_day_id', $days));
        $this->del($s, 'attendance_days', DB::table('attendance_days')->whereIn('employee_id', $E), 'date');

        // Leave.
        foreach (DB::table('attachments')->where('attachable_type', 'leave_request')->whereIn('attachable_id', $reqIds ?: ['-'])->pluck('path') as $p) {
            $this->files[] = $p;
        }
        $this->del($s, 'attachments (leave)', DB::table('attachments')->where('attachable_type', 'leave_request')->whereIn('attachable_id', $reqIds ?: ['-']), 'name');
        $this->del($s, 'leave_approvals', DB::table('leave_approvals')->whereIn('leave_request_id', $reqIds ?: ['-']), 'stage');
        $this->del($s, 'leave_requests', DB::table('leave_requests')->whereIn('employee_id', $E), 'starts_on');
        $this->del($s, 'leave_balances', DB::table('leave_balances')->whereIn('employee_id', $E));

        // Money. Paid runs were checked in blockers(); only unpaid ones can hold these rows.
        $this->del($s, 'pf_ledger', DB::table('pf_ledger')->where(fn ($w) => $w->whereIn('employee_id', $E)->orWhereIn('item_id', $items ?: ['-'])));
        $this->del($s, 'payroll_adjustments', DB::table('payroll_adjustments')->where(fn ($w) => $w->whereIn('item_id', $items ?: ['-'])->orWhereIn('created_by', $E)), 'label');
        $this->del($s, 'payroll_items', DB::table('payroll_items')->whereIn('employee_id', $E));
        $this->del($s, 'contractor_claims', DB::table('contractor_claims')->whereIn('employee_id', $E), 'id');
        $this->del($s, 'salary_structures', DB::table('salary_structures')->whereIn('employee_id', $E), 'effective_from');
        $this->del($s, 'bank_accounts', DB::table('bank_accounts')->whereIn('employee_id', $E), 'bank');

        // People records.
        foreach (DB::table('employee_documents')->whereIn('employee_id', $E)->pluck('path') as $p) {
            $this->files[] = $p;
        }
        foreach ($emps->pluck('avatar_path')->filter() as $p) {
            $this->files[] = $p;
        }
        $this->del($s, 'employee_documents', DB::table('employee_documents')->whereIn('employee_id', $E), 'name');
        $this->del($s, 'employee_assets', DB::table('employee_assets')->whereIn('employee_id', $E), 'name');
        $this->del($s, 'activity_log_entries (about them)', DB::table('activity_log_entries')->where(fn ($w) => $w
            ->where(fn ($x) => $x->where('subject_type', 'employee')->whereIn('subject_id', $E))
            ->orWhere(fn ($x) => $x->where('subject_type', 'leave_request')->whereIn('subject_id', $reqIds ?: ['-']))
            ->orWhere(fn ($x) => $x->where('subject_type', 'claim')->whereIn('subject_id', $claimIds ?: ['-']))));

        // Surviving rows that merely point at them lose the pointer (the DB would do the same on delete; this counts it).
        foreach (self::NULLABLE_POINTERS as [$t, $c]) {
            if ($t === 'tasks' && $c === 'assignee_id') {
                continue;
            }
            $this->update($s, "{$t}.{$c}", DB::table($t)->whereIn($c, $E), [$c => null], 'row kept, pointer cleared');
        }

        // Logins.
        $emails = $users->pluck('email')->all();
        $this->del($s, 'sessions', DB::table('sessions')->whereIn('user_id', $U ?: ['-']), 'id');
        $this->del($s, 'notifications', DB::table('notifications')->where('notifiable_type', User::class)->whereIn('notifiable_id', $U ?: ['-']), 'type');
        $this->del($s, 'model_has_roles', DB::table('model_has_roles')->where('model_type', User::class)->whereIn('model_id', $U ?: ['-']), 'model_id');
        $this->del($s, 'model_has_permissions', DB::table('model_has_permissions')->where('model_type', User::class)->whereIn('model_id', $U ?: ['-']), 'model_id');
        $this->del($s, 'heartbeat_ticks', DB::table('heartbeat_ticks')->whereIn('user_id', $U ?: ['-']), 'minute');
        $this->del($s, 'password_reset_requests', DB::table('password_reset_requests')->whereIn('user_id', $U ?: ['-']));
        $this->del($s, 'password_reset_tokens', DB::table('password_reset_tokens')->whereIn('email', $emails ?: ['-']), 'email');
        $this->del($s, 'users', DB::table('users')->whereIn('id', $U ?: ['-']), 'email');
        $this->del($s, 'employees', DB::table('employees')->whereIn('id', $E), 'code', detail: $emps->map(fn ($e) => "{$e->code} {$e->name}")->all());
    }

    /** Stops before any change that cannot be done without losing real data. @param list<string> $E @param list<string> $U */
    private function blockers(array $E, array $U): void
    {
        $b = [];
        $paid = fn ($q) => $q->select('id')->from('payroll_runs')->where('status', 'paid');
        $n = DB::table('payroll_items')->whereIn('employee_id', $E)->whereIn('run_id', $paid)->count();
        $n && $b[] = "{$n} payroll item(s) of these people sit in PAID runs (payroll_items.employee_id and pf_ledger are RESTRICT)";
        $n = DB::table('payroll_adjustments')->whereIn('created_by', $E)->whereIn('item_id', fn ($q) => $q->select('id')->from('payroll_items')->whereIn('run_id', $paid))->count();
        $n && $b[] = "{$n} adjustment(s) in PAID runs were created by these people (payroll_adjustments.created_by is NOT NULL, RESTRICT)";
        $n = DB::table('contractor_claims')->whereIn('employee_id', $E)->where('status', 'paid')->count();
        $n && $b[] = "{$n} PAID contractor claim(s) belong to these people (contractor_claims.employee_id is RESTRICT)";
        foreach (DB::table('projects')->whereIn('lead_employee_id', $E)->get(['key', 'name']) as $p) {
            $b[] = "project {$p->name} ({$p->key}) is led by one of them and is not being deleted (projects.lead_employee_id is NOT NULL, CASCADE); give it a new lead first";
        }
        $remaining = DB::table('users')->whereNotIn('id', $U ?: ['-'])->where('role', '!=', Access::SYSTEM_ADMIN)->count();
        $managers = User::permission('manage_access')->whereNotIn('users.id', $U ?: ['-'])->count();
        $managers === 0 && $b[] = 'nobody with Roles & permissions (manage_access) would remain';
        $remaining === 0 && $b[] = 'no staff login would remain';
        if ($b !== []) {
            throw new CleanupBlocked($b);
        }
    }

    // ---------------------------------------------------------------- system admin

    private function systemAdmin(): void
    {
        if (! ($this->o['system_admin'] ?? false)) {
            return;
        }
        $s = 'System Admin';
        $email = strtolower(trim((string) ($this->o['admin_email'] ?? 'admin@hr.vivacombd.com')));
        Access::sync();
        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();
        if (! $user) {
            $this->generatedPassword = Str::random(16);
            User::create([
                'name' => 'System Admin', 'email' => $email, 'password' => $this->generatedPassword, 'role' => Access::SYSTEM_ADMIN,
                'must_change_password' => true, 'email_verified_at' => now(),
            ]);
            $this->note($s, 'users', 1, "create {$email}, random password, must change at first sign-in", 'create');

            return;
        }
        if ($user->employee_id) {
            throw new CleanupBlocked(["{$email} belongs to an employee; refusing to turn a staff login into the System Admin. Use --admin-email with another address"]);
        }
        if ($user->role !== Access::SYSTEM_ADMIN || ! $user->hasRole(Access::SYSTEM_ADMIN)) {
            $user->update(['role' => Access::SYSTEM_ADMIN]);
            $user->syncRoles([Access::SYSTEM_ADMIN]);
            $this->note($s, 'users', 1, "{$email} exists; role set to system_admin (password untouched)", 'update');
        }
    }

    // ---------------------------------------------------------------- helpers

    /** @return list<string> */
    private function list(?string $csv): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $csv)), fn ($v) => $v !== ''));
    }

    /** @param list<string>|null $detail */
    private function del(string $section, string $table, Builder $q, string $label = 'id', ?array $detail = null): void
    {
        $count = (clone $q)->count();
        if ($count === 0) {
            return;
        }
        $sample = $detail ?? (clone $q)->limit(5)->pluck($label)->map(fn ($v) => (string) $v)->all();
        $q->delete();
        $this->add($section, 'delete', $table, $count, $sample, $detail === null);
    }

    /** @param array<string, mixed> $set */
    private function update(string $section, string $what, Builder $q, array $set, string $why): void
    {
        $count = (clone $q)->count();
        if ($count === 0) {
            return;
        }
        $q->update($set);
        $this->lines[] = ['section' => $section, 'verb' => 'update', 'table' => $what, 'count' => $count, 'detail' => $why];
    }

    private function note(string $section, string $table, int $count, string $detail, string $verb = 'keep'): void
    {
        $this->lines[] = ['section' => $section, 'verb' => $verb, 'table' => $table, 'count' => $count, 'detail' => $detail];
    }

    /** @param list<string> $sample */
    private function add(string $section, string $verb, string $table, int $count, array $sample, bool $truncate): void
    {
        $text = implode(', ', array_slice($sample, 0, 5)).($truncate && $count > count($sample) ? ', ...' : '');
        $this->lines[] = ['section' => $section, 'verb' => $verb, 'table' => $table, 'count' => $count, 'detail' => $text];
    }

    /** Aborts when the schema has a foreign key to employees/users that no step above knows about. */
    private function assertSchemaCovered(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        $rows = DB::select('select TABLE_NAME t, COLUMN_NAME c from information_schema.KEY_COLUMN_USAGE where TABLE_SCHEMA = database() and REFERENCED_TABLE_NAME in (?, ?)', ['employees', 'users']);
        $unknown = array_values(array_filter(array_map(fn ($r) => "{$r->t}.{$r->c}", $rows), fn ($k) => ! in_array($k, self::HANDLED_FKS, true)));
        if ($unknown !== []) {
            throw new CleanupBlocked(array_map(fn ($k) => "foreign key {$k} points at employees/users and this command does not know how to satisfy it", $unknown));
        }
    }
}
