<?php

namespace App\Payroll;

/**
 * Hasil hitung satu slip gaji.
 */
final class PayslipResult
{
    /**
     * @param  list<array{group: string, code: string, label: string, line_amount: float, is_taxable: bool, note: ?string, quantity: ?float}>  $lines
     */
    public function __construct(
        public readonly array $lines,
        public readonly float $totalEarnings,
        public readonly float $totalDeductions,
        public readonly float $netPay,
        public readonly float $employerContributions,
        public readonly float $employerBpjs,
        public readonly float $employeeBpjs,
        public readonly float $grossPay,
        public readonly float $pph21,
        public readonly float $pph21Dtp,
        public readonly string $taxMethod,
        public readonly string $terCategory,
        public readonly ?float $terRate,
        public readonly float $pensionDeduction,
    ) {
    }

    public function line(string $code): ?array
    {
        foreach ($this->lines as $line) {
            if ($line['code'] === $code) {
                return $line;
            }
        }

        return null;
    }

    public function amount(string $code): float
    {
        return (float) ($this->line($code)['line_amount'] ?? 0);
    }
}
