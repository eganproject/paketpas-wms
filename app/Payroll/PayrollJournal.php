<?php

namespace App\Payroll;

use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\PayslipLine;
use App\Tenancy\TenantContext;

/**
 * Jurnal gaji ke modul Akuntansi (bila modul itu aktif untuk klien).
 *
 * Saat proses gaji disetujui (purpose "accrual"):
 *   D Beban Gaji & Tunjangan    pendapatan karyawan − potongan absen/telat
 *                               + PPh 21 yang ditanggung perusahaan
 *   D Beban BPJS Perusahaan     iuran BPJS bagian perusahaan
 *     K Utang BPJS              iuran BPJS perusahaan + karyawan
 *     K Utang PPh 21            PPh 21 dipotong/ditanggung − DTP − kelebihan potong
 *     K Utang Potongan Gaji     potongan lain (koperasi, kasbon, ...)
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
    public const POSTER = 'App\\Accounting\\JournalPoster';

    /** Potongan yang memotong upah (bukan diteruskan ke pihak lain). */
    private const PAY_CUTS = ['absence', 'late'];

    private const NOT_EXPENSE = ['pph21_dtp', 'pph21_refund'];

    public function available(): bool
    {
        if (! class_exists(self::POSTER)) {
            return false;
        }

        $tenantId = TenantContext::current()->id();

        return app(\App\Billing\ModuleAccess::class)->enabled($tenantId, 'accounting');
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

        $earnings = $sum(fn ($l) => $l->group === PayslipCalculator::EARNING && ! in_array($l->code, self::NOT_EXPENSE, true));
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
            ['bpjs_payable', -($employerBpjs + $employeeBpjs), "Iuran BPJS {$period}"],
            ['pph21_payable', -($withheld + $companyTax - $dtp - $refund), "PPh 21 {$period}"],
            [$this->deductionsAccount(), -$others, "Potongan gaji lain {$period}"],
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

    public function reverse(PayrollRun $run, string $purpose): void
    {
        if ($this->available()) {
            app(self::POSTER)->reverse($run, $purpose);
        }
    }

    /** @param  list<array{account: string, debit: float, credit: float, memo: string}>  $lines */
    private function post(PayrollRun $run, mixed $date, string $description, array $lines, string $purpose): void
    {
        if (! $this->available() || $lines === []) {
            return;
        }

        app(self::POSTER)->post($run, $date, $description, $lines, $purpose);
    }

    /**
     * Akun potongan lain. Bagan akun lama mungkin belum punya akunnya; saat
     * itu potongan ikut Utang Gaji.
     */
    private function deductionsAccount(): string
    {
        $accountModel = 'App\\Models\\Account';

        if (class_exists($accountModel) && $accountModel::query()->where('system_key', 'payroll_deductions_payable')->exists()) {
            return 'payroll_deductions_payable';
        }

        return 'salaries_payable';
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
