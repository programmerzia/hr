<?php

namespace App\Domain\Payroll\Actions;

use App\Domain\Leave\Services\Encashment;
use App\Domain\Payroll\Services\MakerChecker;
use App\Domain\Payroll\Services\PayrollPeriod;
use App\Domain\Payroll\Services\RunBuilder;
use App\Domain\Payroll\Support\Fail;
use App\Domain\Payroll\Support\PayrollNotification;
use App\Models\Employee;
use App\Models\PayrollItem;
use App\Models\PayrollPolicy;
use App\Models\PayrollRun;
use App\Models\PfLedger;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ApproveRun
{
    public function __construct(private RunBuilder $builder) {}

    public function __invoke(PayrollRun $run, Employee $by): PayrollRun
    {
        return DB::transaction(function () use ($run, $by) {
            $run = PayrollRun::lockForUpdate()->findOrFail($run->id);
            if ($run->status !== 'review') {
                Fail::with('Only runs in review can be approved.');
            }
            $this->checkApprover($run, $by);
            $this->checkFresh($run);
            $unacked = PayrollItem::where('run_id', $run->id)->where('hold', false)->where('variance_flag', true)->whereNull('variance_ack_at')->exists();
            if ($unacked) {
                Fail::with('Acknowledge all flagged items before approving.');
            }
            $at = now();
            $self = MakerChecker::conflict($run, $by);
            $run->update(['status' => 'approved', 'approved_by' => $by->id, 'approved_at' => $at, 'locked_at' => $at, 'self_approved' => $self !== null]);
            if ($self !== null) {
                $this->builder->log($run, $by, 'approved their own run (one-person approval is on): '.$self);
            }
            $this->snapshot($run, $at);
            $this->consumeEncashment($run, $by);
            $this->builder->log($run, $by, 'approved and locked the run');
            $label = PayrollPeriod::runTitle($run);
            $n = new PayrollNotification("Payroll for {$label} approved", "{$by->name} approved and locked the run. Mark it as paid after the bank transfer.", "/payroll/{$run->id}");
            User::permission('manage_payroll')->staff()->get()->reject(fn (User $u) => $u->employee_id === $by->id)->each->notify($n);

            return $run;
        });
    }

    private function checkApprover(PayrollRun $run, Employee $by): void
    {
        if ($reason = MakerChecker::blockReason($run, $by)) {
            Fail::with($reason.' Another approver has to approve it.');
        }
    }

    /** Re-prices every item in memory; any difference from what was reviewed stops the approval. */
    private function checkFresh(PayrollRun $run): void
    {
        $changed = [];
        [$attendance, $money] = $this->builder->policies($run);
        foreach (PayrollItem::with('employee')->where('run_id', $run->id)->get() as $item) {
            $emp = $item->employee;
            $values = $emp ? $this->builder->price($run, $emp, $this->builder->adjustmentRows($item), $attendance, $money) : null;
            if (! $values || (int) $values['net'] !== (int) $item->net) {
                $changed[] = $emp?->name ?? 'an employee';
            }
        }
        if ($changed !== []) {
            Fail::with('Numbers changed since review — recompute and resubmit. Changed: '.implode(', ', $changed).'.');
        }
    }

    /** A settlement pays out the leave balance, so it is marked as encashed the moment the run is approved. */
    private function consumeEncashment(PayrollRun $run, Employee $by): void
    {
        if ($run->kind !== 'settlement' || ! $run->employee_id) {
            return;
        }
        $held = PayrollItem::where('run_id', $run->id)->where('employee_id', $run->employee_id)->where('hold', true)->exists();
        $employee = Employee::find($run->employee_id);
        if ($employee && ! $held) {
            Encashment::consume($employee, (int) $run->year, $by);
        }
    }

    /** Freeze every item (components, slices and policy ids are already on it) and write PF ledger rows. */
    private function snapshot(PayrollRun $run, $at): void
    {
        $items = PayrollItem::where('run_id', $run->id)->get();
        PayrollItem::where('run_id', $run->id)->update(['snapshot_at' => $at]);
        PfLedger::where('run_id', $run->id)->delete();
        foreach ($items as $item) {
            $policy = $item->payroll_policy_id ? PayrollPolicy::find($item->payroll_policy_id) : null;
            if (! $policy?->pf_enabled || $item->hold || ($item->pf <= 0 && $item->pf_employer <= 0)) {
                continue;
            }
            $prior = PfLedger::where('employee_id', $item->employee_id)
                ->where(fn ($q) => $q->where('year', '<', $run->year)->orWhere(fn ($q) => $q->where('year', $run->year)->where('month', '<=', $run->month)))
                ->orderByDesc('year')->orderByDesc('month')->orderByDesc('created_at')->first();
            PfLedger::create([
                'item_id' => $item->id, 'run_id' => $run->id, 'employee_id' => $item->employee_id,
                'year' => $run->year, 'month' => $run->month,
                'employee_amount' => $item->pf, 'employer_amount' => $item->pf_employer,
                'cumulative_employee' => ($prior->cumulative_employee ?? 0) + $item->pf,
                'cumulative_employer' => ($prior->cumulative_employer ?? 0) + $item->pf_employer,
            ]);
        }
    }
}
