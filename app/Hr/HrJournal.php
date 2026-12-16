<?php

namespace App\Hr;

use App\Accounting\JournalPoster;
use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanInstallment;
use App\Models\Reimbursement;

/**
 * Jurnal Reimbursement & Kasbon di luar proses gaji (bila modul Akuntansi
 * aktif). Yang lewat gaji dijurnal oleh PayrollJournal.
 *
 *   Kasbon/pinjaman disetujui      D Piutang Karyawan / K Kas & Bank
 *   Cicilan dibayar tunai          D Kas & Bank / K Piutang Karyawan
 *   Reimbursement dibayar langsung D Beban Reimbursement / K Kas & Bank
 */
class HrJournal
{
    public function __construct(private readonly JournalPoster $poster) {}

    public function loan(EmployeeLoan $loan): void
    {
        if (! JournalPoster::enabled()) {
            return;
        }

        if (in_array($loan->status, [ApprovalFlow::APPROVED, EmployeeLoan::PAID_OFF], true)) {
            $amount = (float) $loan->principal;
            $memo = "Pencairan {$loan->code}";
            $this->poster->post($loan, $loan->disbursed_at ?? now(), $memo, [
                ['account' => 'employee_receivable', 'debit' => $amount, 'credit' => 0.0, 'memo' => $memo],
                ['account' => 'cash', 'debit' => 0.0, 'credit' => $amount, 'memo' => $memo],
            ], 'disbursement');
        } else {
            $this->poster->reverse($loan, 'disbursement');
        }
    }

    public function installment(EmployeeLoanInstallment $installment): void
    {
        if (! JournalPoster::enabled()) {
            return;
        }

        if ($installment->paid_at && $installment->paid_via === 'manual') {
            $amount = (float) $installment->amount;
            $memo = "Cicilan {$installment->number} {$installment->loan?->code}";
            $this->poster->post($installment, $installment->paid_at, $memo, [
                ['account' => 'cash', 'debit' => $amount, 'credit' => 0.0, 'memo' => $memo],
                ['account' => 'employee_receivable', 'debit' => 0.0, 'credit' => $amount, 'memo' => $memo],
            ], 'payment');
        } else {
            $this->poster->reverse($installment, 'payment');
        }
    }

    public function reimbursement(Reimbursement $claim): void
    {
        if (! JournalPoster::enabled()) {
            return;
        }

        if ($claim->paid_at && $claim->payout === 'direct' && $claim->payroll_run_id === null) {
            $amount = $claim->payableAmount();
            $memo = "Reimbursement {$claim->code}";
            $this->poster->post($claim, $claim->paid_at, $memo, [
                ['account' => 'reimbursement_expense', 'debit' => $amount, 'credit' => 0.0, 'memo' => $memo],
                ['account' => 'cash', 'debit' => 0.0, 'credit' => $amount, 'memo' => $memo],
            ], 'payment');
        } else {
            $this->poster->reverse($claim, 'payment');
        }
    }

    /** Dipakai AutoJournal::rebuild saat modul Akuntansi baru dinyalakan. */
    public function rebuild(): int
    {
        $count = 0;

        foreach (EmployeeLoan::query()->lazyById(200) as $loan) {
            $this->loan($loan);
            $count++;
        }

        foreach (EmployeeLoanInstallment::query()->with('loan:id,code')->where('paid_via', 'manual')->lazyById(200) as $installment) {
            $this->installment($installment);
            $count++;
        }

        foreach (Reimbursement::query()->whereNotNull('paid_at')->where('payout', 'direct')->lazyById(200) as $claim) {
            $this->reimbursement($claim);
            $count++;
        }

        return $count;
    }
}
