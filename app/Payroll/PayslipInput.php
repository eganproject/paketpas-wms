<?php

namespace App\Payroll;

/**
 * Semua bahan untuk menghitung satu slip gaji. Dibuat oleh PayrollRunner dari
 * data karyawan, absensi, dan isian slip; dipisah supaya perhitungannya bisa
 * dites tanpa database.
 */
final class PayslipInput
{
    /**
     * @param  list<array{code: string, label: string, kind: string, calculation: string, amount: float, is_fixed: bool, is_taxable: bool}>  $components
     * @param  list<array{kind: string, label: string, amount: float, is_taxable: bool}>  $manualLines
     * @param  array{gross: float, pph21: float, pension: float, months: int}  $yearToDate  slip sebelumnya di tahun pajak yang sama
     * @param  list<array{group: string, code: string, label: string, amount: float, is_taxable: bool, note?: ?string}>  $extraLines
     *   baris otomatis dari modul lain: reimbursement, cicilan kasbon
     */
    public function __construct(
        public readonly string $payBasis = 'monthly',
        public readonly float $baseSalary = 0,
        public readonly float $dailyWage = 0,
        public readonly string $ptkpStatus = 'TK/0',
        public readonly ?string $taxMethod = null,
        public readonly bool $taxable = true,
        public readonly bool $bpjsKesehatan = true,
        public readonly int $kesExtraMembers = 0,
        public readonly bool $bpjsKetenagakerjaan = true,
        public readonly bool $bpjsPension = true,
        public readonly array $components = [],
        public readonly int $periodWorkdays = 0,
        public readonly int $employedWorkdays = 0,
        public readonly int $presentDays = 0,
        public readonly int $absentDays = 0,
        public readonly int $permissionDays = 0,
        public readonly int $lateCount = 0,
        public readonly int $lateMinutes = 0,
        public readonly int $overtimeDays = 0,
        public readonly float $overtimeHours = 0,
        public readonly float $overtimeHolidayHours = 0,
        public readonly array $manualLines = [],
        public readonly bool $finalPeriod = false,
        public readonly array $yearToDate = ['gross' => 0, 'pph21' => 0, 'pension' => 0, 'months' => 0],
        // Jam lembur tertimbang (jam × pengali PP 35/2021) dari pengajuan
        // lembur & absensi. Null = pakai isian jam manual di slip.
        public readonly ?float $overtimeWeightedHours = null,
        public readonly ?string $overtimeNote = null,
        public readonly array $extraLines = [],
        // Masa kerja (bulan) saat hari raya bila THR dibayar periode ini.
        public readonly ?float $thrServiceMonths = null,
        // Upah sebulan rata-rata untuk THR karyawan harian.
        public readonly float $thrAverageWage = 0,
    ) {
    }
}
