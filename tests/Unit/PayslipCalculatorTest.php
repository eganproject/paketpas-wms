<?php

namespace Tests\Unit;

use App\Payroll\PayrollConfig;
use App\Payroll\PayslipCalculator;
use App\Payroll\PayslipInput;
use App\Payroll\TaxDefaults;
use App\Payroll\TaxTables;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Angka diharapkan dihitung manual dari aturan (PP 58/2023, PMK 168/2023,
 * tarif BPJS 2026), bukan disalin dari keluaran kode.
 */
class PayslipCalculatorTest extends TestCase
{
    private function calc(array $config = []): PayslipCalculator
    {
        return new PayslipCalculator(PayrollConfig::make(array_merge(PayrollConfig::DEFAULTS, $config)), TaxTables::defaults());
    }

    private const NO_BPJS = ['payroll.bpjs_kesehatan' => false, 'payroll.bpjs_ketenagakerjaan' => false];

    #[Test]
    public function tabel_ter_bawaan_lengkap_dan_berurutan(): void
    {
        $this->assertCount(44, TaxDefaults::terA());
        $this->assertCount(40, TaxDefaults::terB());
        $this->assertCount(41, TaxDefaults::terC());

        foreach (TaxDefaults::all() as $rows) {
            $previous = 0;
            foreach ($rows as $index => [$upper, $rate]) {
                if ($index === count($rows) - 1) {
                    $this->assertNull($upper);
                } else {
                    $this->assertGreaterThan($previous, $upper);
                    $previous = $upper;
                }
            }
        }

        $tables = TaxTables::defaults();
        $this->assertSame(0.0, $tables->terRate('A', 5_400_000));
        $this->assertSame(0.25, $tables->terRate('A', 5_400_001));
        $this->assertSame(34.0, $tables->terRate('C', 2_000_000_000));
        $this->assertSame(1.0, $tables->terRate('B', 9_200_000));
        $this->assertSame('B', TaxTables::category('K/1'));
        $this->assertSame('C', TaxTables::category('K/3'));
    }

    #[Test]
    public function pasal_17_berlapis(): void
    {
        $tables = TaxTables::defaults();
        $this->assertSame(3_000_000.0, $tables->pasal17(60_000_000));
        // 60jt×5% + 190jt×15% + 50jt×25%
        $this->assertSame(3_000_000.0 + 28_500_000 + 12_500_000, $tables->pasal17(300_000_000));
    }

    #[Test]
    public function contoh_djp_15_juta_k0_ter_6_persen(): void
    {
        $result = $this->calc(self::NO_BPJS)->calculate(new PayslipInput(baseSalary: 15_000_000, ptkpStatus: 'K/0', periodWorkdays: 21, employedWorkdays: 21));

        $this->assertSame(6.0, $result->terRate);
        $this->assertSame(900_000.0, $result->pph21);
        $this->assertSame(14_100_000.0, $result->netPay);
    }

    #[Test]
    public function gaji_10_juta_dengan_semua_bpjs(): void
    {
        $result = $this->calc()->calculate(new PayslipInput(baseSalary: 10_000_000, ptkpStatus: 'TK/0', periodWorkdays: 21, employedWorkdays: 21, presentDays: 21));

        $this->assertSame(400_000.0, $result->amount('bpjs_kes_company'));
        $this->assertSame(100_000.0, $result->amount('bpjs_kes_employee'));
        $this->assertSame(370_000.0, $result->amount('jht_company'));
        $this->assertSame(200_000.0, $result->amount('jht_employee'));
        $this->assertSame(24_000.0, $result->amount('jkk_company'));
        $this->assertSame(30_000.0, $result->amount('jkm_company'));
        $this->assertSame(200_000.0, $result->amount('jp_company'));
        $this->assertSame(100_000.0, $result->amount('jp_employee'));

        // Bruto = gaji + BPJS Kes, JKK, JKM perusahaan = 10.454.000 → TER A 2,5%.
        $this->assertSame(10_454_000.0, $result->grossPay);
        $this->assertSame(2.5, $result->terRate);
        $this->assertSame(261_350.0, $result->pph21);
        $this->assertSame(9_338_650.0, $result->netPay);
        $this->assertSame(1_024_000.0, $result->employerContributions);
        $this->assertSame(300_000.0, $result->pensionDeduction);
    }

    #[Test]
    public function batas_upah_jp_dan_bpjs_kesehatan(): void
    {
        $result = $this->calc()->calculate(new PayslipInput(baseSalary: 15_000_000, periodWorkdays: 21, employedWorkdays: 21));

        $this->assertSame(110_863.0, $result->amount('jp_employee'));
        $this->assertSame(221_726.0, $result->amount('jp_company'));
        $this->assertSame(120_000.0, $result->amount('bpjs_kes_employee'));
        $this->assertSame(480_000.0, $result->amount('bpjs_kes_company'));
        // JHT tidak dibatasi.
        $this->assertSame(300_000.0, $result->amount('jht_employee'));
    }

    #[Test]
    public function masa_desember_memakai_pasal_17_dan_mengurangi_yang_sudah_dipotong(): void
    {
        $result = $this->calc()->calculate(new PayslipInput(
            baseSalary: 10_000_000, ptkpStatus: 'TK/0', periodWorkdays: 21, employedWorkdays: 21, finalPeriod: true,
            yearToDate: ['gross' => 11 * 10_454_000, 'pph21' => 11 * 261_350, 'pension' => 11 * 300_000, 'months' => 11],
        ));

        // Bruto setahun 125.448.000 − biaya jabatan 6.000.000 − iuran 3.600.000
        // − PTKP 54.000.000 = PKP 61.848.000 → PPh 3.277.200; sudah dipotong 2.874.850.
        $this->assertNull($result->terRate);
        $this->assertSame(61_848_000.0, $result->amount('annual_pkp'));
        $this->assertSame(3_277_200.0, $result->amount('annual_tax'));
        $this->assertSame(402_350.0, $result->pph21);
    }

    #[Test]
    public function kelebihan_potong_di_masa_terakhir_dikembalikan(): void
    {
        $result = $this->calc(self::NO_BPJS)->calculate(new PayslipInput(
            baseSalary: 4_000_000, ptkpStatus: 'K/3', periodWorkdays: 21, employedWorkdays: 21, finalPeriod: true,
            yearToDate: ['gross' => 44_000_000, 'pph21' => 150_000, 'pension' => 0, 'months' => 11],
        ));

        $this->assertSame(-150_000.0, $result->pph21);
        $this->assertSame(150_000.0, $result->amount('pph21_refund'));
        $this->assertSame(4_150_000.0, $result->netPay);
    }

    #[Test]
    public function gross_up_memberi_tunjangan_sebesar_pajak(): void
    {
        $result = $this->calc(self::NO_BPJS + ['payroll.pph21_method' => PayrollConfig::METHOD_GROSS_UP])
            ->calculate(new PayslipInput(baseSalary: 10_000_000, ptkpStatus: 'TK/0', periodWorkdays: 21, employedWorkdays: 21));

        // T = 2,25% × (10.000.000 + T) → 230.179.
        $this->assertSame(230_179.0, $result->amount('tax_allowance'));
        $this->assertSame(230_179.0, $result->pph21);
        $this->assertSame(10_000_000.0, $result->netPay);
        $this->assertSame(10_230_179.0, $result->grossPay);
    }

    #[Test]
    public function pph_ditanggung_perusahaan_tidak_memotong_gaji(): void
    {
        $result = $this->calc(self::NO_BPJS + ['payroll.pph21_method' => PayrollConfig::METHOD_COMPANY])
            ->calculate(new PayslipInput(baseSalary: 15_000_000, ptkpStatus: 'K/0', periodWorkdays: 21, employedWorkdays: 21));

        $this->assertSame(15_000_000.0, $result->netPay);
        $this->assertSame(900_000.0, $result->amount('pph21_company'));
        $this->assertNull($result->line('pph21'));
    }

    #[Test]
    public function metode_per_karyawan_menimpa_pengaturan(): void
    {
        $result = $this->calc(self::NO_BPJS)->calculate(new PayslipInput(baseSalary: 15_000_000, ptkpStatus: 'K/0', taxMethod: PayrollConfig::METHOD_COMPANY, periodWorkdays: 21, employedWorkdays: 21));

        $this->assertSame(PayrollConfig::METHOD_COMPANY, $result->taxMethod);
        $this->assertSame(15_000_000.0, $result->netPay);
    }

    #[Test]
    public function saklar_bpjs_dan_pajak_bisa_dimatikan(): void
    {
        $result = $this->calc(self::NO_BPJS + ['payroll.pph21' => false])
            ->calculate(new PayslipInput(baseSalary: 20_000_000, periodWorkdays: 21, employedWorkdays: 21));

        $this->assertSame(20_000_000.0, $result->netPay);
        $this->assertSame(0.0, $result->employerContributions);
        $this->assertNull($result->line('pph21'));
        $this->assertNull($result->line('bpjs_base'));

        // Hanya JP dimatikan.
        $onlyNoJp = $this->calc(['payroll.jp' => false])->calculate(new PayslipInput(baseSalary: 5_000_000, periodWorkdays: 21, employedWorkdays: 21));
        $this->assertNull($onlyNoJp->line('jp_employee'));
        $this->assertNotNull($onlyNoJp->line('jht_employee'));

        // Karyawan tidak ikut BPJS Kesehatan.
        $optOut = $this->calc()->calculate(new PayslipInput(baseSalary: 5_000_000, bpjsKesehatan: false, periodWorkdays: 21, employedWorkdays: 21));
        $this->assertNull($optOut->line('bpjs_kes_employee'));
    }

    #[Test]
    public function insentif_dtp_dikembalikan_tunai(): void
    {
        $result = $this->calc(self::NO_BPJS + ['payroll.pph21_dtp' => true])
            ->calculate(new PayslipInput(baseSalary: 8_000_000, ptkpStatus: 'TK/0', periodWorkdays: 21, employedWorkdays: 21));

        // TER A 8.000.000 = 1,5% → 120.000, dibayar kembali sebagai insentif.
        $this->assertSame(120_000.0, $result->pph21);
        $this->assertSame(120_000.0, $result->pph21Dtp);
        $this->assertSame(8_000_000.0, $result->netPay);

        $above = $this->calc(self::NO_BPJS + ['payroll.pph21_dtp' => true])
            ->calculate(new PayslipInput(baseSalary: 12_000_000, ptkpStatus: 'TK/0', periodWorkdays: 21, employedWorkdays: 21));
        $this->assertSame(0.0, $above->pph21Dtp);
    }

    #[Test]
    public function potongan_tidak_hadir_telat_dan_prorata(): void
    {
        $result = $this->calc(self::NO_BPJS + ['payroll.pph21' => false, 'payroll.late_deduction' => 'per_minute', 'payroll.late_deduction_amount' => 1_000])
            ->calculate(new PayslipInput(baseSalary: 5_200_000, periodWorkdays: 26, employedWorkdays: 26, presentDays: 24, absentDays: 2, lateCount: 3, lateMinutes: 45));

        $this->assertSame(400_000.0, $result->amount('absence'));
        $this->assertSame(45_000.0, $result->amount('late'));
        $this->assertSame(4_755_000.0, $result->netPay);

        $prorated = $this->calc(self::NO_BPJS + ['payroll.pph21' => false])
            ->calculate(new PayslipInput(baseSalary: 5_200_000, periodWorkdays: 26, employedWorkdays: 13));
        $this->assertSame(2_600_000.0, $prorated->amount('base'));
    }

    #[Test]
    public function upah_harian_komponen_dan_lembur(): void
    {
        $daily = $this->calc(self::NO_BPJS + ['payroll.pph21' => false])->calculate(new PayslipInput(
            payBasis: 'daily', dailyWage: 150_000, periodWorkdays: 22, employedWorkdays: 22, presentDays: 20, absentDays: 2,
            components: [
                ['code' => 'makan', 'label' => 'Uang makan', 'kind' => 'earning', 'calculation' => 'per_present_day', 'amount' => 20_000, 'is_fixed' => false, 'is_taxable' => true],
                ['code' => 'koperasi', 'label' => 'Koperasi', 'kind' => 'deduction', 'calculation' => 'fixed', 'amount' => 50_000, 'is_fixed' => false, 'is_taxable' => false],
            ],
        ));

        $this->assertSame(3_000_000.0, $daily->amount('base'));
        $this->assertSame(400_000.0, $daily->amount('component:makan'));
        $this->assertNull($daily->line('absence'));
        $this->assertSame(3_350_000.0, $daily->netPay);

        // Upah sejam 3.460.000/173 = 20.000; 2 hari, 5 jam: 2×1,5 + 3×2 = 9 jam × 20.000.
        $overtime = $this->calc(self::NO_BPJS + ['payroll.pph21' => false])
            ->calculate(new PayslipInput(baseSalary: 3_460_000, periodWorkdays: 21, employedWorkdays: 21, overtimeDays: 2, overtimeHours: 5, overtimeHolidayHours: 1));
        $this->assertSame(180_000.0 + 40_000.0, $overtime->amount('overtime'));
    }

    #[Test]
    public function tunjangan_tetap_ikut_dasar_bpjs(): void
    {
        $result = $this->calc()->calculate(new PayslipInput(baseSalary: 5_000_000, periodWorkdays: 21, employedWorkdays: 21, components: [
            ['code' => 'jabatan', 'label' => 'Tunjangan jabatan', 'kind' => 'earning', 'calculation' => 'fixed', 'amount' => 1_000_000, 'is_fixed' => true, 'is_taxable' => true],
        ]));

        $this->assertSame(6_000_000.0, $result->amount('bpjs_base'));
        $this->assertSame(60_000.0, $result->amount('bpjs_kes_employee'));

        $baseOnly = $this->calc(['payroll.bpjs_wage_basis' => 'base', 'payroll.bpjs_min_wage' => 5_500_000])->calculate(new PayslipInput(baseSalary: 5_000_000, periodWorkdays: 21, employedWorkdays: 21));
        $this->assertSame(5_500_000.0, $baseOnly->amount('bpjs_base'));
    }
}
