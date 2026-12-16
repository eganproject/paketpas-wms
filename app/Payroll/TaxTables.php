<?php

namespace App\Payroll;

use App\Models\PayrollTaxBracket;
use InvalidArgumentException;

/**
 * Tabel TER dan Pasal 17 yang berlaku untuk klien aktif: milik klien bila
 * sudah disimpan, selain itu bawaan dari TaxDefaults.
 */
class TaxTables
{
    /** @var array<string, list<array{0: float|null, 1: float}>> */
    private array $tables;

    /** @param  array<string, list<array{0: int|float|null, 1: int|float}>>|null  $tables */
    public function __construct(?array $tables = null)
    {
        $this->tables = $tables ?? self::forCurrentTenant();
    }

    public static function defaults(): self
    {
        return new self(TaxDefaults::all());
    }

    /** @return array<string, list<array{0: float|null, 1: float}>> */
    public static function forCurrentTenant(): array
    {
        $stored = PayrollTaxBracket::query()
            ->orderBy('table_code')
            ->orderByRaw('upper_limit IS NULL')
            ->orderBy('upper_limit')
            ->get(['table_code', 'upper_limit', 'rate'])
            ->groupBy('table_code');

        $tables = [];

        foreach (TaxDefaults::all() as $code => $rows) {
            $tables[$code] = $stored->has($code)
                ? $stored[$code]->map(fn (PayrollTaxBracket $row) => [
                    $row->upper_limit === null ? null : (float) $row->upper_limit,
                    (float) $row->rate,
                ])->values()->all()
                : $rows;
        }

        return $tables;
    }

    /** @return list<array{0: float|null, 1: float}> */
    public function table(string $code): array
    {
        return $this->tables[$code] ?? throw new InvalidArgumentException("Tabel pajak {$code} tidak dikenal.");
    }

    public static function category(string $ptkpStatus): string
    {
        return TaxDefaults::PTKP_CATEGORY[$ptkpStatus] ?? 'A';
    }

    /** Tarif TER (persen) untuk bruto sebulan. */
    public function terRate(string $category, float $gross): float
    {
        $rows = $this->table('ter_'.strtolower($category));

        foreach ($rows as [$upper, $rate]) {
            if ($upper === null || $gross <= $upper) {
                return (float) $rate;
            }
        }

        return (float) end($rows)[1];
    }

    /** PPh terutang setahun dari PKP dengan tarif berlapis Pasal 17. */
    public function pasal17(float $taxableIncome): float
    {
        $tax = 0.0;
        $lower = 0.0;

        foreach ($this->table(TaxDefaults::PASAL_17) as [$upper, $rate]) {
            if ($taxableIncome <= $lower) {
                break;
            }

            $slice = ($upper === null ? $taxableIncome : min($taxableIncome, $upper)) - $lower;
            $tax += $slice * $rate / 100;

            if ($upper === null) {
                break;
            }

            $lower = (float) $upper;
        }

        return floor($tax);
    }
}
