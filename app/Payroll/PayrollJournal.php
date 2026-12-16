<?php

namespace App\Payroll;

use App\Accounting\JournalPoster;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\PayslipLine;

/**
 * Jurnal gaji ke modul Akuntansi (bila modul itu aktif untuk klien).
 *
 * Saat proses gaji disetujui (purpose "accrual"):
 *   D Beban Gaji & Tunjangan    pendapatan karyawan − potongan absen/telat
 *                               + PPh 21 yang ditanggung perusahaan
 *   D Beban BPJS Perusahaan     iuran BPJS bagian perusahaan
 *   D Beban Reimbursement       reimbursement yang dibayar lewat gaji
 *     K Utang BPJS              iuran BPJS perusahaan + karyawan
 *     K Utang PPh 21            PPh 21 dipotong/ditanggung − DTP − kelebihan potong
 *     K Utang Potongan Gaji     potongan lain (koperasi, ...)
 *     K Piutang Karyawan        cicilan kasbon/pinjaman yang dipotong
 *     K Utang Gaji              gaji bersih
 * Saat dibayar (purpose "payment"):
 *   D Utang Gaji / K Kas & Bank sebesar gaji bersih.
 *
 * Insentif PPh 21 DTP tidak dijurnal: pajaknya dipotong lalu dikembalikan
 * tunai ke karyawan, jadi tidak ada beban maupun utang ke negara.
 *
 * Akun ditunjuk lewat system_key bagan akun modul Akuntansi; kode dan nama
 * akun bisa diubah klien.
 */
class PayrollJournal
{
    public function __construct(private readonly JournalPoster $poster) {}

    /** Potongan yang memotong upah (bukan diteruskan ke pihak lain). */
    private const PAY_CUTS = ['absence', 'late'];

    private const NOT_EXPENSE = ['pph21_dtp', 'pph21_refund'];

    /** Modul Akuntansi aktif untuk klien ini? */
    public function available(): bool
    {
        return JournalPoster::enabled();
    }

    /**
     * Baris jurnal pengakuan beban gaji satu proses gaji.
     *
     * @return list<array{account: string, debit: float, credit: float, memo: string}>
     */
    public function accrualLines(PayrollRun $run): array
    {
        $lines = PayslipLine::query()
            ->whereIn('payslip_id', Payslip::query()->where('payroll_run_id', $run->id)->select('id'))
            ->get(['group', 'code', 'line_amount']);

        $sum = fn (callable $filter) => round($lines->filter($filter)->sum('line_amount'), 2);

        $earnings = $sum(fn ($l) => $l->group === PayslipCalculator::EARNING && ! in_array($l->code, self::NOT_EXPENSE, true) && ! str_starts_with($l->code, 'reimbursement:'));
        $reimbursements = $sum(fn ($l) => $l->group === PayslipCalculator::EARNING && str_starts_with($l->code, 'reimbursement:'));
        $loans = $sum(fn ($l) => $l->group === PayslipCalculator::DEDUCTION && str_starts_with($l->code, 'loan:'));
        $payCuts = $sum(fn ($l) => $l->group === PayslipCalculator::DEDUCTION && in_array($l->code, self::PAY_CUTS, true));
        $companyTax = $sum(fn ($l) => $l->group === PayslipCalculator::EMPLOYER && $l->code === 'pph21_company');
        $employerBpjs = $sum(fn ($l) => $l->group === PayslipCalculator::EMPLOYER && $l->code !== 'pph21_company');
        $employeeBpjs = $sum(fn ($l) => $l->group === PayslipCalculator::DEDUCTION && (str_starts_with($l->code, 'bpjs_') || str_starts_with($l->code, 'jht_') || str_starts_with($l->code, 'jp_')));
        $withheld = $sum(fn ($l) => $l->group === PayslipCalculator::DEDUCTION && $l->code === 'pph21');
        $dtp = $sum(fn ($l) => $l->group === PayslipCalculator::EARNING && $l->code === 'pph21_dtp');
        $refund = $sum(fn ($l) => $l->group === PayslipCalculator::EARNING && $l->code === 'pph21_refund');
        $others = $sum(fn ($l) => $l->group === PayslipCalculator::DEDUCTION && (str_starts_with($l->code, 'component:') || str_starts_with($l->code, 'manual:')));
        $net = round((float) Payslip::query()->where('payroll_run_id', $run->id)->sum('net_pay'), 2);

        $period = $run->periodLabel();
        $entries = [
            ['salary_expense', $earnings - $payCuts + $companyTax, "Gaji & tunjangan {$period}"],
            ['bpjs_expense', $employerBpjs, "Iuran BPJS perusahaan {$period}"],
            ['reimbursement_expense', $reimbursements, "Reimbursement karyawan {$period}"],
            ['bpjs_payable', -($employerBpjs + $employeeBpjs), "Iuran BPJS {$period}"],
            ['pph21_payable', -($withheld + $companyTax - $dtp - $refund), "PPh 21 {$period}"],
            ['payroll_deductions_payable', -$others, "Potongan gaji lain {$period}"],
            ['employee_receivable', -$loans, "Cicilan kasbon/pinjaman {$period}"],
            ['salaries_payable', -$net, "Gaji bersih {$period}"],
        ];

        return $this->toLines($entries);
    }

    /** @return list<array{account: string, debit: float, credit: float, memo: string}> */
    public function paymentLines(PayrollRun $run): array
    {
        $net = round((float) Payslip::query()->where('payroll_run_id', $run->id)->sum('net_pay'), 2);
        $period = $run->periodLabel();

        return $this->toLines([
            ['salaries_payable', $net, "Pembayaran gaji {$period}"],
            ['cash', -$net, "Pembayaran gaji {$period}"],
        ]);
    }

    public function postAccrual(PayrollRun $run): void
    {
        $this->post($run, $run->approved_at ?? now(), "Gaji {$run->periodLabel()} ({$run->code})", $this->accrualLines($run), 'accrual');
    }

    public function postPayment(PayrollRun $run): void
    {
        $this->post($run, $run->pay_date ?? now(), "Pembayaran gaji {$run->periodLabel()} ({$run->code})", $this->paymentLines($run), 'payment');
    }

    /**
     * Samakan jurnal satu proses gaji dengan statusnya sekarang: draft tanpa
     * jurnal, disetujui = akrual, dibayar = akrual + pembayaran. Dipakai
     * saat jurnal otomatis dibuat ulang (mis. modul Akuntansi baru
     * dinyalakan sesudah gaji disetujui atau dibayar).
     */
    public function sync(PayrollRun $run): void
    {
        if (! $this->available()) {
            return;
        }

        if (in_array($run->status, [PayrollRun::APPROVED, PayrollRun::PAID], true)) {
            $this->poster->post($run, $run->approved_at ?? now(), "Gaji {$run->periodLabel()} ({$run->code})", $this->accrualLines($run), 'accrual');
        } else {
            $this->poster->reverse($run, 'accrual');
        }

        if ($run->status === PayrollRun::PAID) {
            $this->poster->post($run, $run->pay_date ?? now(), "Pembayaran gaji {$run->periodLabel()} ({$run->code})", $this->paymentLines($run), 'payment');
        } else {
            $this->poster->reverse($run, 'payment');
        }
    }

    public function reverse(PayrollRun $run, string $purpose): void
    {
        if ($this->available()) {
            $this->poster->reverse($run, $purpose);
        }
    }

    /** @param  list<array{account: string, debit: float, credit: float, memo: string}>  $lines */
    private function post(PayrollRun $run, mixed $date, string $description, array $lines, string $purpose): void
    {
        if (! $this->available() || $lines === []) {
            return;
        }

        $this->poster->post($run, $date, $description, $lines, $purpose);
    }

    /**
     * @param  list<array{0: string, 1: float, 2: string}>  $entries  positif = debit, negatif = kredit
     * @return list<array{account: string, debit: float, credit: float, memo: string}>
     */
    private function toLines(array $entries): array
    {
        $lines = [];

        foreach ($entries as [$account, $amount, $memo]) {
            $amount = round($amount, 2);

            if ($amount == 0) {
                continue;
            }

            $lines[] = [
                'account' => $account,
                'debit' => $amount > 0 ? $amount : 0.0,
                'credit' => $amount < 0 ? -$amount : 0.0,
                'memo' => $memo,
            ];
        }

        return $lines;
    }
}
