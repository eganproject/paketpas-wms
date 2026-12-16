<?php

namespace App\Hr;

use App\Billing\ModuleAccess;
use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanInstallment;
use App\Models\PayrollRun;
use App\Models\Reimbursement;
use Illuminate\Support\Collection;

/**
 * Reimbursement (ikut gaji) dan cicilan kasbon yang masuk proses gaji.
 *
 * Saat proses gaji draft dihitung, baris yang jatuh tempo ditempelkan ke
 * proses itu (payroll_run_id) supaya tidak terambil dua kali oleh proses
 * lain. Hitung ulang melepas dan menempel lagi; menghapus proses gaji
 * melepasnya lewat foreign key (nullOnDelete). Ditandai lunas saat proses
 * gajinya ditandai dibayar.
 */
class PayrollClaims
{
    public function enabled(): bool
    {
        return ModuleAccess::active(ModuleAccess::HR_CLAIMS);
    }

    /**
     * Tempelkan reimbursement & cicilan yang jatuh tempo ke proses gaji draft
     * ini, lalu kembalikan baris slipnya per karyawan.
     *
     * @param  Collection<int, int>  $employeeIds
     * @return Collection<int, list<array<string, mixed>>> per id karyawan
     */
    public function attach(PayrollRun $run, Collection $employeeIds): Collection
    {
        if (! $this->enabled()) {
            return collect();
        }

        $this->release($run);
        $end = $run->period_end->format('Y-m-d');

        Reimbursement::query()
            ->awaitingPayroll()
            ->whereNull('payroll_run_id')
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('expense_date', '<=', $end)
            ->update(['payroll_run_id' => $run->id]);

        $loanIds = EmployeeLoan::query()->where('status', ApprovalFlow::APPROVED)->whereIn('employee_id', $employeeIds)->pluck('id');
        EmployeeLoanInstallment::query()
            ->whereIn('employee_loan_id', $loanIds)
            ->whereNull('paid_at')
            ->whereNull('payroll_run_id')
            ->where('period', '<=', $run->period)
            ->update(['payroll_run_id' => $run->id]);

        return $this->attached($run, $employeeIds);
    }

    /**
     * Baris slip dari yang sudah tertempel ke proses gaji ini.
     *
     * @param  Collection<int, int>  $employeeIds
     * @return Collection<int, list<array<string, mixed>>>
     */
    public function attached(PayrollRun $run, Collection $employeeIds): Collection
    {
        if (! $this->enabled()) {
            return collect();
        }

        $lines = [];

        Reimbursement::query()
            ->with('type:id,name,is_taxable')
            ->where('payroll_run_id', $run->id)
            ->whereIn('employee_id', $employeeIds)
            ->orderBy('expense_date')->orderBy('id')
            ->get()
            ->each(function (Reimbursement $claim) use (&$lines) {
                $lines[$claim->employee_id][] = [
                    'group' => 'earning',
                    'code' => 'reimbursement:'.$claim->id,
                    'label' => trim('Reimbursement '.($claim->type?->name ?? '')),
                    'amount' => $claim->payableAmount(),
                    'is_taxable' => (bool) $claim->type?->is_taxable,
                    'note' => $claim->code.' · '.$claim->expense_date->translatedFormat('j M Y'),
                ];
            });

        EmployeeLoanInstallment::query()
            ->with('loan:id,code,kind,employee_id,installments')
            ->where('payroll_run_id', $run->id)
            ->whereHas('loan', fn ($query) => $query->whereIn('employee_id', $employeeIds))
            ->orderBy('period')->orderBy('number')
            ->get()
            ->each(function (EmployeeLoanInstallment $installment) use (&$lines) {
                $loan = $installment->loan;
                $lines[$loan->employee_id][] = [
                    'group' => 'deduction',
                    'code' => 'loan:'.$installment->id,
                    'label' => 'Cicilan '.mb_strtolower(EmployeeLoan::KINDS[$loan->kind] ?? 'kasbon'),
                    'amount' => (float) $installment->amount,
                    'is_taxable' => false,
                    'note' => $loan->code.' · cicilan '.$installment->number.'/'.$loan->installments,
                ];
            });

        return collect($lines);
    }

    /** Lepas semua yang tertempel ke proses gaji draft ini. */
    public function release(PayrollRun $run): void
    {
        Reimbursement::query()->where('payroll_run_id', $run->id)->whereNull('paid_at')->update(['payroll_run_id' => null]);
        EmployeeLoanInstallment::query()->where('payroll_run_id', $run->id)->whereNull('paid_at')->update(['payroll_run_id' => null]);
    }

    /** Proses gaji ditandai dibayar: reimbursement & cicilannya lunas. */
    public function markPaid(PayrollRun $run): void
    {
        $now = now();

        Reimbursement::query()->where('payroll_run_id', $run->id)->whereNull('paid_at')->update(['paid_at' => $now]);

        $loanIds = EmployeeLoanInstallment::query()->where('payroll_run_id', $run->id)->whereNull('paid_at')->pluck('employee_loan_id')->unique();
        EmployeeLoanInstallment::query()->where('payroll_run_id', $run->id)->whereNull('paid_at')
            ->update(['paid_at' => $now, 'paid_via' => 'payroll']);

        EmployeeLoan::query()->whereIn('id', $loanIds)->get()->each->refreshPaidOff();
    }
}
