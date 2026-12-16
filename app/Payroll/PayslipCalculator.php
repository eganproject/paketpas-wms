<?php

namespace App\Payroll;

/**
 * Menghitung satu slip gaji: pendapatan, potongan, BPJS, PPh 21, dan gaji
 * bersih. Semua tarif datang dari PayrollConfig dan TaxTables.
 *
 * Kelompok baris:
 *  - earning   : pendapatan karyawan (gaji, tunjangan, lembur, tunjangan PPh).
 *  - deduction : potongan dari gaji (absen, telat, iuran BPJS karyawan, PPh 21,
 *                potongan lain).
 *  - employer  : beban perusahaan yang tidak dibayar ke karyawan (iuran BPJS
 *                perusahaan, PPh 21 yang ditanggung perusahaan).
 *  - info      : keterangan (dasar upah BPJS, bruto, tarif TER).
 *
 * PPh 21 (PP 58/2023, PMK 168/2023):
 *  - Masa Januari–November dan masa yang bukan terakhir: TER bulanan ×
 *    penghasilan bruto sebulan.
 *  - Masa pajak terakhir (Desember, atau karyawan berhenti): PPh setahun
 *    dengan tarif Pasal 17 dikurangi PPh yang sudah dipotong di masa
 *    sebelumnya. Hasil negatif = kelebihan potong, dikembalikan ke karyawan.
 *  - Bruto = pendapatan kena pajak − potongan gaji (absen/telat) + iuran BPJS
 *    Kesehatan, JKK, dan JKM yang dibayar perusahaan. JHT & JP perusahaan
 *    tidak termasuk.
 */
class PayslipCalculator
{
    public const EARNING = 'earning';

    public const DEDUCTION = 'deduction';

    public const EMPLOYER = 'employer';

    public const INFO = 'info';

    public function __construct(
        private readonly PayrollConfig $config,
        private readonly TaxTables $tables,
    ) {
    }

    public function calculate(PayslipInput $in): PayslipResult
    {
        $c = $this->config;
        $lines = [];
        $add = function (string $group, string $code, string $label, float $amount, bool $taxable = false, ?string $note = null, ?float $quantity = null) use (&$lines) {
            $lines[] = [
                'group' => $group, 'code' => $code, 'label' => $label,
                'line_amount' => round($amount), 'is_taxable' => $taxable,
                'note' => $note, 'quantity' => $quantity,
            ];
        };

        $daily = $in->payBasis === 'daily';
        $periodDays = max(0, $in->periodWorkdays);
        $employedDays = min($periodDays, max(0, $in->employedWorkdays));

        // ── Gaji pokok ────────────────────────────────────────────────
        if ($daily) {
            $base = $in->dailyWage * $in->presentDays;
            $add(self::EARNING, 'base', 'Upah harian', $base, true, $in->presentDays.' hari × '.self::rupiah($in->dailyWage), $in->presentDays);
            $contractMonthly = $in->dailyWage * $periodDays;
        } else {
            $base = $in->baseSalary;
            $note = null;

            if ($periodDays > 0 && $employedDays < $periodDays) {
                $base = $in->baseSalary * $employedDays / $periodDays;
                $note = "Prorata {$employedDays}/{$periodDays} hari kerja";
            }

            $add(self::EARNING, 'base', 'Gaji pokok', $base, true, $note);
            $contractMonthly = $in->baseSalary;
        }

        // ── Komponen tetap/variabel ───────────────────────────────────
        $fixedAllowances = 0.0;

        foreach ($in->components as $component) {
            [$amount, $note, $qty] = match ($component['calculation']) {
                'per_present_day' => [$component['amount'] * $in->presentDays, $in->presentDays.' hari × '.self::rupiah($component['amount']), (float) $in->presentDays],
                'percent_of_base' => [$contractMonthly * $component['amount'] / 100, self::percent($component['amount']).' gaji pokok', null],
                default => [$component['amount'], null, null],
            };

            if ($amount == 0) {
                continue;
            }

            if ($component['kind'] === 'deduction') {
                $add(self::DEDUCTION, 'component:'.$component['code'], $component['label'], $amount, false, $note, $qty);

                continue;
            }

            $add(self::EARNING, 'component:'.$component['code'], $component['label'], $amount, $component['is_taxable'], $note, $qty);

            if ($component['is_fixed'] && $component['calculation'] !== 'per_present_day') {
                $fixedAllowances += $amount;
            }
        }

        // ── Lembur ────────────────────────────────────────────────────
        $hourly = ($contractMonthly + $fixedAllowances) / max(1, $c->float('payroll.overtime_divisor'));

        if ($c->bool('payroll.overtime') && $in->overtimeWeightedHours !== null) {
            // Dari pengajuan lembur & absensi: pengali sudah dihitung per hari.
            if ($in->overtimeWeightedHours > 0) {
                $add(self::EARNING, 'overtime', 'Lembur', $hourly * $in->overtimeWeightedHours, true,
                    trim(($in->overtimeNote ? $in->overtimeNote.' · ' : '').self::number($in->overtimeWeightedHours).' jam tertimbang × upah sejam '.self::rupiah(round($hourly))),
                    $in->overtimeHours + $in->overtimeHolidayHours);
            }
        } elseif ($c->bool('payroll.overtime') && ($in->overtimeHours > 0 || $in->overtimeHolidayHours > 0)) {
            // Jam pertama tiap hari lembur 1,5x, jam berikutnya 2x.
            $firstHours = min($in->overtimeHours, max(1, $in->overtimeDays));
            $nextHours = max(0, $in->overtimeHours - $firstHours);
            $amount = $hourly * ($firstHours * $c->float('payroll.overtime_first_hour_rate') + $nextHours * $c->float('payroll.overtime_next_hour_rate'))
                + $hourly * $in->overtimeHolidayHours * $c->float('payroll.overtime_holiday_rate');
            $parts = array_filter([
                $in->overtimeHours > 0 ? self::number($in->overtimeHours).' jam hari kerja' : null,
                $in->overtimeHolidayHours > 0 ? self::number($in->overtimeHolidayHours).' jam hari libur' : null,
            ]);
            $add(self::EARNING, 'overtime', 'Lembur', $amount, true, implode(', ', $parts).' · upah sejam '.self::rupiah(round($hourly)), $in->overtimeHours + $in->overtimeHolidayHours);
        }

        // ── THR (PP 36/2021, Permenaker 6/2016) ───────────────────────
        if ($in->thrServiceMonths !== null && $in->thrServiceMonths >= 1) {
            $wage = $daily
                ? $in->thrAverageWage
                : $contractMonthly + ($c->string('payroll.thr_basis') === 'base' ? 0 : $fixedAllowances);
            $months = (int) floor($in->thrServiceMonths);
            $factor = $months >= 12 ? 1.0 : $months / 12;
            $note = $months >= 12 ? 'Masa kerja ≥ 12 bulan: 1 bulan upah' : "Prorata {$months}/12 bulan";
            $add(self::EARNING, 'thr', 'THR Keagamaan', $wage * $factor, true, $note.' × '.self::rupiah(round($wage)), (float) $months);
        }

        // ── Potongan kehadiran ────────────────────────────────────────
        if (! $daily) {
            $absent = $in->absentDays + ($c->bool('payroll.deduct_permission_leave') ? $in->permissionDays : 0);
            $mode = $c->string('payroll.absence_deduction');

            if ($absent > 0 && $mode !== 'none') {
                $perDay = $mode === 'fixed'
                    ? $c->float('payroll.absence_deduction_amount')
                    : ($periodDays > 0 ? $in->baseSalary / $periodDays : 0);
                $add(self::DEDUCTION, 'absence', 'Potongan tidak hadir', $perDay * $absent, true, $absent.' hari × '.self::rupiah(round($perDay)), (float) $absent);
            }
        }

        $lateMode = $c->string('payroll.late_deduction');
        $lateAmount = $c->float('payroll.late_deduction_amount');

        if ($lateMode === 'per_minute' && $in->lateMinutes > 0) {
            $add(self::DEDUCTION, 'late', 'Potongan telat', $in->lateMinutes * $lateAmount, true, $in->lateMinutes.' menit × '.self::rupiah($lateAmount), (float) $in->lateMinutes);
        } elseif ($lateMode === 'per_occurrence' && $in->lateCount > 0) {
            $add(self::DEDUCTION, 'late', 'Potongan telat', $in->lateCount * $lateAmount, true, $in->lateCount.' kali × '.self::rupiah($lateAmount), (float) $in->lateCount);
        }

        // ── Baris manual (bonus, THR, kasbon, ...) ─────────────────────
        foreach ($in->manualLines as $index => $manual) {
            $group = $manual['kind'] === 'deduction' ? self::DEDUCTION : self::EARNING;
            $add($group, 'manual:'.$index, $manual['label'], (float) $manual['amount'], $group === self::EARNING && $manual['is_taxable']);
        }

        // ── Baris otomatis modul lain (reimbursement, kasbon) ─────────
        foreach ($in->extraLines as $line) {
            $group = $line['group'] === 'deduction' ? self::DEDUCTION : self::EARNING;
            $add($group, $line['code'], $line['label'], (float) $line['amount'], $group === self::EARNING && $line['is_taxable'], $line['note'] ?? null);
        }

        // ── BPJS ──────────────────────────────────────────────────────
        $bpjsBase = $contractMonthly + ($c->string('payroll.bpjs_wage_basis') === 'base' ? 0 : $fixedAllowances);
        $bpjsBase = max($bpjsBase, $c->float('payroll.bpjs_min_wage'));
        $employerBpjs = 0.0;
        $employeeBpjs = 0.0;
        $pension = 0.0;
        $taxableBenefits = 0.0;
        $bpjsAny = false;

        if ($in->bpjsKesehatan && $c->bool('payroll.bpjs_kesehatan') && $bpjsBase > 0) {
            $bpjsAny = true;
            $kesBase = min($bpjsBase, $c->float('payroll.bpjs_kes_wage_cap') ?: $bpjsBase);
            $company = round($kesBase * $c->rate('payroll.bpjs_kes_company_rate'));
            $employee = round($kesBase * $c->rate('payroll.bpjs_kes_employee_rate'));
            $family = round($kesBase * $c->rate('payroll.bpjs_kes_family_rate') * max(0, $in->kesExtraMembers));
            $add(self::EMPLOYER, 'bpjs_kes_company', 'BPJS Kesehatan (perusahaan)', $company, false, self::percent($c->float('payroll.bpjs_kes_company_rate')).' × '.self::rupiah($kesBase));
            $add(self::DEDUCTION, 'bpjs_kes_employee', 'BPJS Kesehatan', $employee, false, self::percent($c->float('payroll.bpjs_kes_employee_rate')).' × '.self::rupiah($kesBase));

            if ($family > 0) {
                $add(self::DEDUCTION, 'bpjs_kes_family', 'BPJS Kesehatan keluarga tambahan', $family, false, $in->kesExtraMembers.' orang × '.self::percent($c->float('payroll.bpjs_kes_family_rate')));
            }

            $employerBpjs += $company;
            $employeeBpjs += $employee + $family;
            $taxableBenefits += $company;
        }

        if ($in->bpjsKetenagakerjaan && $c->bool('payroll.bpjs_ketenagakerjaan') && $bpjsBase > 0) {
            if ($c->tk('jht')) {
                $bpjsAny = true;
                $company = round($bpjsBase * $c->rate('payroll.jht_company_rate'));
                $employee = round($bpjsBase * $c->rate('payroll.jht_employee_rate'));
                $add(self::EMPLOYER, 'jht_company', 'BPJS JHT (perusahaan)', $company, false, self::percent($c->float('payroll.jht_company_rate')));
                $add(self::DEDUCTION, 'jht_employee', 'BPJS JHT', $employee, false, self::percent($c->float('payroll.jht_employee_rate')));
                $employerBpjs += $company;
                $employeeBpjs += $employee;
                $pension += $employee;
            }

            if ($c->tk('jkk')) {
                $bpjsAny = true;
                $company = round($bpjsBase * $c->rate('payroll.jkk_rate'));
                $add(self::EMPLOYER, 'jkk_company', 'BPJS JKK (perusahaan)', $company, false, self::percent($c->float('payroll.jkk_rate')));
                $employerBpjs += $company;
                $taxableBenefits += $company;
            }

            if ($c->tk('jkm')) {
                $bpjsAny = true;
                $company = round($bpjsBase * $c->rate('payroll.jkm_rate'));
                $add(self::EMPLOYER, 'jkm_company', 'BPJS JKM (perusahaan)', $company, false, self::percent($c->float('payroll.jkm_rate')));
                $employerBpjs += $company;
                $taxableBenefits += $company;
            }

            if ($c->tk('jp') && $in->bpjsPension) {
                $bpjsAny = true;
                $jpBase = min($bpjsBase, $c->float('payroll.jp_wage_cap') ?: $bpjsBase);
                $company = round($jpBase * $c->rate('payroll.jp_company_rate'));
                $employee = round($jpBase * $c->rate('payroll.jp_employee_rate'));
                $add(self::EMPLOYER, 'jp_company', 'BPJS JP (perusahaan)', $company, false, self::percent($c->float('payroll.jp_company_rate')).' × '.self::rupiah($jpBase));
                $add(self::DEDUCTION, 'jp_employee', 'BPJS JP', $employee, false, self::percent($c->float('payroll.jp_employee_rate')).' × '.self::rupiah($jpBase));
                $employerBpjs += $company;
                $employeeBpjs += $employee;
                $pension += $employee;
            }
        }

        if ($bpjsAny) {
            $add(self::INFO, 'bpjs_base', 'Dasar upah BPJS', $bpjsBase);
        }

        // ── PPh 21 ────────────────────────────────────────────────────
        // Closure biasa (bukan fn) supaya membaca $lines terbaru, termasuk
        // baris pajak yang ditambahkan setelah ini.
        $sum = function (string $group, ?bool $taxable = null) use (&$lines): float {
            return (float) array_sum(array_map(
                fn (array $line) => $line['line_amount'],
                array_filter($lines, fn (array $line) => $line['group'] === $group && ($taxable === null || $line['is_taxable'] === $taxable)),
            ));
        };

        $grossBeforeTax = $sum(self::EARNING, true) - $sum(self::DEDUCTION, true) + $taxableBenefits;
        $category = TaxTables::category($in->ptkpStatus);
        $method = $c->taxMethod($in->taxMethod);
        $tax = 0.0;
        $allowance = 0.0;
        $terRate = null;
        $dtp = 0.0;
        $gross = max(0, $grossBeforeTax);
        $annual = null;

        if ($in->taxable && $c->bool('payroll.pph21')) {
            $compute = function (float $grossThisMonth) use ($in, $category, $pension, &$terRate, &$annual): float {
                if ($in->finalPeriod) {
                    $annual = $this->annual($in, $grossThisMonth, $pension);
                    $terRate = null;

                    return $annual['tax_this_period'];
                }

                $terRate = $this->tables->terRate($category, $grossThisMonth);

                return floor($grossThisMonth * $terRate / 100);
            };

            if ($method === PayrollConfig::METHOD_GROSS_UP) {
                // Tunjangan PPh = PPh atas (bruto + tunjangan). Diulang sampai
                // stabil; di batas lapisan TER bisa berayun, ambil yang besar.
                $allowance = 0.0;
                $seen = [];

                for ($i = 0; $i < 60; $i++) {
                    $next = max(0, $compute($gross + $allowance));

                    if ($next == $allowance) {
                        break;
                    }

                    if (isset($seen[(string) $next])) {
                        $allowance = max($allowance, $next);
                        break;
                    }

                    $seen[(string) $next] = true;
                    $allowance = $next;
                }

                $tax = $compute($gross + $allowance);

                if ($tax > 0 || $allowance > 0) {
                    $tax = max($tax, $allowance);
                    $allowance = $tax;
                }

                if ($allowance > 0) {
                    $add(self::EARNING, 'tax_allowance', 'Tunjangan PPh 21', $allowance, true);
                    $gross += $allowance;
                }
            } else {
                $tax = $compute($gross);
            }

            $dtpEligible = $c->bool('payroll.pph21_dtp') && $tax > 0
                && ($gross - $allowance) <= $c->float('payroll.pph21_dtp_max_gross');

            if ($method === PayrollConfig::METHOD_COMPANY) {
                if ($tax != 0 && ! $dtpEligible) {
                    $add(self::EMPLOYER, 'pph21_company', 'PPh 21 ditanggung perusahaan', $tax);
                }
            } elseif ($tax > 0) {
                $add(self::DEDUCTION, 'pph21', 'PPh 21', $tax);
            } elseif ($tax < 0) {
                // Kelebihan potong di masa terakhir dikembalikan ke karyawan.
                $add(self::EARNING, 'pph21_refund', 'Pengembalian kelebihan PPh 21', -$tax, false);
            }

            if ($dtpEligible) {
                $dtp = $tax;

                if ($method !== PayrollConfig::METHOD_COMPANY) {
                    $add(self::EARNING, 'pph21_dtp', 'Insentif PPh 21 DTP', $dtp, false, 'PMK 105/2025, dibayar tunai bersama gaji');
                }
            }

            $add(self::INFO, 'tax_gross', 'Penghasilan bruto (dasar PPh 21)', $gross);

            if ($terRate !== null) {
                $add(self::INFO, 'ter', "Tarif TER kategori {$category}", $terRate, false, self::percent($terRate));
            }

            if ($annual !== null) {
                foreach ([
                    'annual_gross' => 'Bruto setahun',
                    'annual_position_cost' => 'Biaya jabatan setahun',
                    'annual_pension' => 'Iuran JHT & JP setahun',
                    'annual_ptkp' => 'PTKP',
                    'annual_pkp' => 'PKP',
                    'annual_tax' => 'PPh 21 setahun (Pasal 17)',
                    'annual_withheld' => 'Sudah dipotong masa sebelumnya',
                ] as $key => $label) {
                    $add(self::INFO, $key, $label, $annual[$key]);
                }
            }
        }

        $earnings = $sum(self::EARNING);
        $deductions = $sum(self::DEDUCTION);

        return new PayslipResult(
            lines: $lines,
            totalEarnings: $earnings,
            totalDeductions: $deductions,
            netPay: $earnings - $deductions,
            employerContributions: $sum(self::EMPLOYER),
            employerBpjs: $employerBpjs,
            employeeBpjs: $employeeBpjs,
            grossPay: $gross,
            pph21: $tax,
            pph21Dtp: $dtp,
            taxMethod: $method,
            terCategory: $category,
            terRate: $terRate,
            pensionDeduction: $pension,
        );
    }

    /**
     * PPh 21 masa pajak terakhir (setahun, Pasal 17).
     *
     * @return array<string, float>
     */
    public function annual(PayslipInput $in, float $grossThisMonth, float $pensionThisMonth): array
    {
        $c = $this->config;
        $months = max(1, (int) $in->yearToDate['months'] + 1);
        $gross = (float) $in->yearToDate['gross'] + $grossThisMonth;
        $positionCost = min($gross * $c->rate('payroll.position_cost_rate'), $c->float('payroll.position_cost_monthly_cap') * $months);
        $pension = (float) $in->yearToDate['pension'] + $pensionThisMonth;
        $ptkp = $this->ptkp($in->ptkpStatus);
        $net = $gross - $positionCost - $pension;
        $pkp = max(0, floor(($net - $ptkp) / 1000) * 1000);
        $tax = $this->tables->pasal17($pkp);
        $withheld = (float) $in->yearToDate['pph21'];

        return [
            'annual_gross' => $gross,
            'annual_position_cost' => round($positionCost),
            'annual_pension' => $pension,
            'annual_ptkp' => $ptkp,
            'annual_pkp' => $pkp,
            'annual_tax' => $tax,
            'annual_withheld' => $withheld,
            'tax_this_period' => $tax - $withheld,
        ];
    }

    public function ptkp(string $status): float
    {
        $c = $this->config;
        $married = str_starts_with($status, 'K/');
        $dependents = min((int) substr($status, strpos($status, '/') + 1), $c->float('payroll.ptkp_max_dependents'));

        return $c->float('payroll.ptkp_base')
            + ($married ? $c->float('payroll.ptkp_married') : 0)
            + $dependents * $c->float('payroll.ptkp_dependent');
    }

    public static function rupiah(float $amount): string
    {
        return 'Rp'.number_format($amount, 0, ',', '.');
    }

    public static function percent(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',').'%';
    }

    public static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');
    }
}
