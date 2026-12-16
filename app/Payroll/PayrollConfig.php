<?php

namespace App\Payroll;


/**
 * Setelan penggajian satu klien: saklar & tarif BPJS, PPh 21, potongan
 * absen/telat, lembur, dan periode gaji.
 *
 * Nilainya diatur klien sendiri di halaman Pengaturan Modul (kelas
 * App\Modules\Definitions\Payroll) dan disimpan di app_settings. Kelas ini
 * satu-satunya tempat payroll membaca setelan, dengan nilai bawaan dari
 * DEFAULTS, sehingga perhitungan tidak pernah memakai angka yang ditulis mati
 * di tempat lain.
 *
 * Nilai bawaan dicek 16 Desember 2026:
 *  - BPJS Kesehatan 4% perusahaan + 1% karyawan, batas upah Rp12.000.000
 *    (Perpres 64/2020), +1% per anggota keluarga tambahan.
 *  - JHT 3,7% + 2%; JKM 0,3%; JKK 0,24% (risiko sangat rendah; 0,54 / 0,89 /
 *    1,27 / 1,74 untuk risiko lebih tinggi) (PP 44/2015 jo. PP 6/2025).
 *  - JP 2% + 1%, batas upah Rp11.086.300 mulai 1 Maret 2026.
 *  - PPh 21: biaya jabatan 5% maks Rp500.000/bulan (Rp6 juta/tahun);
 *    PTKP Rp54 juta + Rp4,5 juta kawin + Rp4,5 juta per tanggungan (maks 3)
 *    (PMK 101/2016).
 *  - PPh 21 DTP 2026 (PMK 105/2025): bruto ≤ Rp10 juta/bulan, hanya sektor
 *    tertentu, jadi bawaannya mati.
 *  - Lembur: upah sejam = 1/173 upah sebulan; jam pertama 1,5x, berikutnya
 *    2x; hari libur 2x (PP 35/2021).
 */
class PayrollConfig
{
    public const METHOD_GROSS = 'gross';

    public const METHOD_GROSS_UP = 'gross_up';

    public const METHOD_COMPANY = 'company';

    public const TAX_METHODS = [
        self::METHOD_GROSS => 'Gross (dipotong dari gaji karyawan)',
        self::METHOD_GROSS_UP => 'Gross-up (diberi tunjangan pajak sebesar PPh 21)',
        self::METHOD_COMPANY => 'Ditanggung perusahaan (tidak dipotong)',
    ];

    public const ABSENCE_MODES = [
        'none' => 'Tidak dipotong',
        'prorate' => 'Proporsional (gaji pokok ÷ hari kerja × hari tidak hadir)',
        'fixed' => 'Nominal tetap per hari tidak hadir',
    ];

    public const LATE_MODES = [
        'none' => 'Tidak dipotong',
        'per_minute' => 'Per menit telat',
        'per_occurrence' => 'Per kali telat',
    ];

    public const BPJS_BASES = [
        'base_fixed' => 'Gaji pokok + tunjangan tetap',
        'base' => 'Gaji pokok saja',
    ];

    /**
     * Kunci data gaji yang hanya terlihat oleh pemegang izin fields.salary
     * (grup data sensitif "Gaji & potongan").
     */
    public const SALARY_FIELDS = [
        'base_salary', 'daily_wage', 'component_amount', 'line_amount', 'total_earnings', 'total_deductions',
        'net_pay', 'gross_pay', 'employer_contributions', 'employer_bpjs', 'employee_bpjs', 'pph21_amount',
        'pph21_dtp', 'pension_deduction', 'total_net_pay', 'total_employer_contributions', 'total_pph21',
        'thr_amount',
    ];

    public const OVERTIME_SOURCES = [
        'attendance' => 'Otomatis dari pengajuan lembur & absensi',
        'manual' => 'Diisi manual per slip gaji',
    ];

    public const THR_BASES = [
        'base_fixed' => 'Gaji pokok + tunjangan tetap',
        'base' => 'Gaji pokok saja',
    ];

    public const DEFAULTS = [
        // Periode
        'payroll.use_cutoff' => false,
        'payroll.cutoff_day' => 25,

        // BPJS Kesehatan
        'payroll.bpjs_kesehatan' => true,
        'payroll.bpjs_kes_company_rate' => 4.0,
        'payroll.bpjs_kes_employee_rate' => 1.0,
        'payroll.bpjs_kes_family_rate' => 1.0,
        'payroll.bpjs_kes_wage_cap' => 12_000_000.0,

        // BPJS Ketenagakerjaan
        'payroll.bpjs_ketenagakerjaan' => true,
        'payroll.jht' => true,
        'payroll.jht_company_rate' => 3.7,
        'payroll.jht_employee_rate' => 2.0,
        'payroll.jkk' => true,
        'payroll.jkk_rate' => 0.24,
        'payroll.jkm' => true,
        'payroll.jkm_rate' => 0.3,
        'payroll.jp' => true,
        'payroll.jp_company_rate' => 2.0,
        'payroll.jp_employee_rate' => 1.0,
        'payroll.jp_wage_cap' => 11_086_300.0,

        // Dasar upah BPJS
        'payroll.bpjs_wage_basis' => 'base_fixed',
        'payroll.bpjs_min_wage' => 0.0,

        // PPh 21
        'payroll.pph21' => true,
        'payroll.pph21_method' => self::METHOD_GROSS,
        'payroll.position_cost_rate' => 5.0,
        'payroll.position_cost_monthly_cap' => 500_000.0,
        'payroll.ptkp_base' => 54_000_000.0,
        'payroll.ptkp_married' => 4_500_000.0,
        'payroll.ptkp_dependent' => 4_500_000.0,
        'payroll.ptkp_max_dependents' => 3,
        'payroll.pph21_dtp' => false,
        'payroll.pph21_dtp_max_gross' => 10_000_000.0,

        // Kehadiran
        'payroll.absence_deduction' => 'prorate',
        'payroll.absence_deduction_amount' => 0.0,
        'payroll.deduct_permission_leave' => false,
        'payroll.late_deduction' => 'none',
        'payroll.late_deduction_amount' => 0.0,

        // Lembur
        'payroll.overtime' => true,
        'payroll.overtime_divisor' => 173,
        'payroll.overtime_first_hour_rate' => 1.5,
        'payroll.overtime_next_hour_rate' => 2.0,
        'payroll.overtime_holiday_rate' => 2.0,
        'payroll.overtime_source' => 'attendance',

        // THR
        'payroll.thr_basis' => 'base_fixed',

        // Slip
        'payroll.slip_note' => '',
    ];

    /** @var array<string, mixed> */
    private array $overrides;

    /** @param  array<string, mixed>  $overrides  untuk tes dan pratinjau */
    public function __construct(array $overrides = [])
    {
        $this->overrides = $overrides;
    }

    public static function make(array $overrides = []): self
    {
        return new self($overrides);
    }

    public function get(string $key): mixed
    {
        if (array_key_exists($key, $this->overrides)) {
            return $this->cast($key, $this->overrides[$key]);
        }

        // Dibaca lewat kerangka Pengaturan Modul (App\Modules\Definitions\Payroll).
        return $this->cast($key, module_setting($key));
    }

    public function bool(string $key): bool
    {
        return (bool) $this->get($key);
    }

    public function float(string $key): float
    {
        return (float) $this->get($key);
    }

    /** Tarif persen sebagai pecahan (4 → 0,04). */
    public function rate(string $key): float
    {
        return $this->float($key) / 100;
    }

    public function string(string $key): string
    {
        return (string) $this->get($key);
    }

    /** Program BPJS Ketenagakerjaan tertentu aktif (saklar induk + saklar program). */
    public function tk(string $program): bool
    {
        return $this->bool('payroll.bpjs_ketenagakerjaan') && $this->bool('payroll.'.$program);
    }

    public function taxMethod(?string $employeeMethod): string
    {
        $method = $employeeMethod ?: $this->string('payroll.pph21_method');

        return array_key_exists($method, self::TAX_METHODS) ? $method : self::METHOD_GROSS;
    }

    /**
     * Ringkasan setelan untuk ditampilkan (halaman Penggajian, slip).
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        return collect(array_keys(self::DEFAULTS))
            ->mapWithKeys(fn (string $key) => [substr($key, strlen('payroll.')) => $this->get($key)])
            ->all();
    }

    private function cast(string $key, mixed $value): mixed
    {
        $default = self::DEFAULTS[$key] ?? null;

        if ($value === null) {
            return $default;
        }

        return match (true) {
            is_bool($default) => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            is_int($default) => (int) $value,
            is_float($default) => (float) $value,
            default => (string) $value,
        };
    }
}
