<?php

namespace App\Inventory\Forecast;

use App\Modules\Definitions\StockForecast;

/** Setelan perhitungan prediksi, dari Pengaturan Modul (bisa ditimpa di tes). */
final class ForecastSettings
{
    public function __construct(
        public readonly int $lookbackDays = 30,
        public readonly int $leadTimeDays = 7,
        public readonly int $safetyDays = 3,
        public readonly int $coverDays = 14,
        public readonly int $deadDays = 60,
    ) {}

    public static function current(): self
    {
        $int = fn (string $key, int $fallback) => is_numeric($value = module_setting($key)) ? (int) $value : $fallback;

        return new self(
            lookbackDays: max(1, $int(StockForecast::LOOKBACK, 30)),
            leadTimeDays: max(0, $int(StockForecast::LEAD_TIME, 7)),
            safetyDays: max(0, $int(StockForecast::SAFETY, 3)),
            coverDays: max(1, $int(StockForecast::COVER, 14)),
            deadDays: max(1, $int(StockForecast::DEAD_DAYS, 60)),
        );
    }

    /** Hari stok harus tersisa saat memesan: waktu tunggu + pengaman. */
    public function reorderDays(): int
    {
        return $this->leadTimeDays + $this->safetyDays;
    }

    /** Jendela "pesan minggu ini": sepekan sebelum batas pesan. */
    public function soonDays(): int
    {
        return $this->reorderDays() + 7;
    }

    /** @return array<string, int> */
    public function toArray(): array
    {
        return [
            'lookback_days' => $this->lookbackDays,
            'lead_time_days' => $this->leadTimeDays,
            'safety_days' => $this->safetyDays,
            'cover_days' => $this->coverDays,
            'dead_days' => $this->deadDays,
        ];
    }
}
