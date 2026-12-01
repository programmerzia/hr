<?php

namespace App\Console\Commands;

use App\Domain\Maintenance\CleanupBlocked;
use App\Domain\Maintenance\GoLiveCleanup as Cleanup;
use Illuminate\Console\Command;

class GoLiveCleanup extends Command
{
    protected $signature = 'app:go-live-cleanup
        {--dry-run : Print what would change and change nothing (the default)}
        {--force : Execute, in one transaction}
        {--remove-employees=VIV-119,VIV-103,VIV-114 : Employee codes to remove with their logins and everything they own}
        {--trial-before=2026-12-01 : Delete trial attendance, unpaid payroll runs, notifications and activity before this date}
        {--keep-activity=settings,policy,attendance_policy,payroll_policy,holiday,leave_type,role,permission,access,employee : Activity subjects kept when trimming trial history}
        {--seed-clients=Northwind Logistics,Harbor Health,Apex Retail Group : Demo clients to delete with their invoices}
        {--seed-projects=Pulse mobile app,Warehouse ERP : Demo projects to delete with their tasks}
        {--dedupe-projects=Payontime : Project names where empty duplicates are deleted}
        {--system-admin : Create the System Admin login (or make sure the role is set)}
        {--admin-email=admin@hr.vivacombd.com : Email of the System Admin login}';

    protected $description = 'One-time go-live cleanup of dummy employees, trial data and seeded demo clients/projects (dry run unless --force)';

    public function handle(): int
    {
        if ($this->option('force') && $this->option('dry-run')) {
            $this->error('Use either --dry-run or --force.');

            return self::INVALID;
        }
        $force = (bool) $this->option('force');
        $cleanup = new Cleanup([
            'remove_employees' => $this->option('remove-employees'), 'trial_before' => $this->option('trial-before'),
            'keep_activity' => $this->option('keep-activity'), 'seed_clients' => $this->option('seed-clients'),
            'seed_projects' => $this->option('seed-projects'), 'dedupe_projects' => $this->option('dedupe-projects'),
            'system_admin' => (bool) $this->option('system-admin'), 'admin_email' => $this->option('admin-email'),
        ]);

        try {
            $result = $cleanup->run($force);
        } catch (CleanupBlocked $e) {
            $this->error('Blocked, nothing was changed:');
            foreach ($e->reasons as $r) {
                $this->line("  - {$r}");
            }

            return self::FAILURE;
        }

        $this->line($force ? 'EXECUTED (committed)' : 'DRY RUN, nothing was changed (add --force to execute)');
        $section = null;
        foreach ($result['lines'] as $l) {
            if ($l['section'] !== $section) {
                $section = $l['section'];
                $this->newLine();
                $this->info($section);
            }
            $this->line(sprintf('  %-7s %-40s %6d  %s', strtoupper($l['verb']), $l['table'], $l['count'], $l['detail']));
        }
        if ($result['changed'] === 0 && ! $result['password']) {
            $this->line('Nothing to do.');
        }
        if ($result['password']) {
            $this->newLine();
            $this->warn("System Admin password (shown once, must be changed at first sign-in): {$result['password']}");
        }
        if ($force) {
            $this->line('Permission cache flushed. Leave balances need no re-proration: removing people does not change anyone else\'s quota.');
        }

        return self::SUCCESS;
    }
}
