<?php

namespace App\Inventory\Forecast;

use Illuminate\Support\Carbon;

/**
 * Satu barang (di satu gudang, atau total semua gudang) dalam prediksi stok.
 *
 * Semua angka turunan dihitung sekali di konstruktor supaya pengurutan dan
 * ringkasan ribuan baris tidak menghitung ulang.
 */
final class ForecastRow
{
    public const HABIS = 'habis';

    public const PESAN = 'pesan';

    public const DIPESAN = 'dipesan';

    public const SEGERA = 'segera';

    public const AMAN = 'aman';

    public const DIAM = 'diam';

    public const STATUSES = [
        self::HABIS => 'Habis',
        self::PESAN => 'Pesan sekarang',
        self::DIPESAN => 'Sudah dipesan',
        self::SEGERA => 'Pesan minggu ini',
        self::AMAN => 'Aman',
        self::DIAM => 'Tidak bergerak',
    ];

    /** Urutan "paling mendesak". */
    private const RANK = [self::HABIS => 0, self::PESAN => 1, self::SEGERA => 2, self::DIPESAN => 3, self::AMAN => 4, self::DIAM => 5];

    /** Rata-rata unit terjual per hari selama periode pengamatan. */
    public readonly float $averagePerDay;

    /** Rata-rata 7 hari terakhir. */
    public readonly float $recentPerDay;

    /** Laju yang dipakai meramal (lonjakan 7 hari terakhir ikut terbaca). */
    public readonly float $perDay;

    public readonly int $available;

    public readonly int $incoming;

    public readonly ?float $daysLeft;

    public readonly int $suggested;

    public readonly string $status;

    public readonly string $trend;

    public readonly ?int $idleDays;

    public readonly bool $isDead;

    public function __construct(
        public readonly int $id,
        public readonly string $sku,
        public readonly string $name,
        public readonly ?string $category,
        public readonly string $unit,
        public readonly bool $active,
        public readonly int $stock,
        public readonly int $minStock,
        public readonly ?float $cost,
        public readonly int $sold,
        public readonly int $soldRecent,
        public readonly int $committed,
        public readonly int $onOrder,
        public readonly int $inProduction,
        public readonly ?Carbon $lastSoldAt,
        public readonly ?Carbon $createdAt,
        public readonly ForecastSettings $settings,
        public readonly Carbon $today,
    ) {
        $this->averagePerDay = max(0, $sold) / max(1, $settings->lookbackDays);
        $this->recentPerDay = $settings->lookbackDays > 7 ? max(0, $soldRecent) / 7 : $this->averagePerDay;
        $this->perDay = $this->recentPerDay > $this->averagePerDay
            ? ($this->averagePerDay + $this->recentPerDay) / 2
            : $this->averagePerDay;

        $this->available = $stock - $committed;
        $this->incoming = max(0, $onOrder) + max(0, $inProduction);
        $this->daysLeft = $this->perDay > 0 ? max(0, $this->available) / $this->perDay : null;

        $this->trend = match (true) {
            $this->averagePerDay <= 0 => $this->recentPerDay > 0 ? 'naik' : 'datar',
            $this->recentPerDay >= $this->averagePerDay * 1.3 => 'naik',
            $this->recentPerDay <= $this->averagePerDay * 0.7 => 'turun',
            default => 'stabil',
        };

        [$this->status, $this->suggested] = $this->decide();

        $this->idleDays = $lastSoldAt ? (int) $lastSoldAt->copy()->startOfDay()->diffInDays($today) : null;
        $since = $lastSoldAt ?? $createdAt;
        $this->isDead = $stock > 0 && $since !== null
            && (int) $since->copy()->startOfDay()->diffInDays($today) >= $settings->deadDays;
    }

    /** @return array{0: string, 1: int} */
    private function decide(): array
    {
        $reorderAt = $this->settings->reorderDays();
        $belowMin = $this->minStock > 0 && $this->available <= $this->minStock;
        $outOfStock = $this->available <= 0 && ($this->perDay > 0 || $this->minStock > 0);

        $status = match (true) {
            $outOfStock => self::HABIS,
            $belowMin, $this->daysLeft !== null && $this->daysLeft <= $reorderAt => self::PESAN,
            $this->daysLeft !== null && $this->daysLeft <= $this->settings->soonDays() => self::SEGERA,
            $this->perDay > 0 => self::AMAN,
            default => self::DIAM,
        };

        if (! in_array($status, [self::HABIS, self::PESAN, self::SEGERA], true)) {
            return [$status, 0];
        }

        // Stok sasaran sesudah barang datang: penjualan selama waktu tunggu,
        // pengaman, dan masa cakupan; minimal batas menipis + 1.
        $target = max(
            (int) ceil($this->perDay * ($reorderAt + $this->settings->coverDays)),
            $this->minStock > 0 ? $this->minStock + 1 : 0,
        );
        $suggested = max(0, $target - max(0, $this->available) - $this->incoming);

        // Kekurangan sudah tertutup PO/produksi yang berjalan.
        if ($suggested === 0) {
            return [$this->incoming > 0 ? self::DIPESAN : self::AMAN, 0];
        }

        return [$status, $suggested];
    }

    public function needsOrder(): bool
    {
        return $this->suggested > 0 && in_array($this->status, [self::HABIS, self::PESAN], true);
    }

    public function rank(): int
    {
        return self::RANK[$this->status];
    }

    public function stockoutDate(): ?Carbon
    {
        return $this->daysLeft === null ? null : $this->today->copy()->addDays((int) floor($this->daysLeft));
    }

    /** Tanggal terakhir aman memesan (bisa sudah lewat). */
    public function orderByDate(): ?Carbon
    {
        return $this->daysLeft === null ? null
            : $this->today->copy()->addDays((int) floor($this->daysLeft) - $this->settings->reorderDays());
    }

    public function stockValue(): ?float
    {
        return $this->cost === null ? null : round($this->cost * max(0, $this->stock), 2);
    }

    public function daysLeftLabel(): string
    {
        return match (true) {
            $this->available <= 0 && ($this->perDay > 0 || $this->stock <= 0) => 'Sudah habis',
            $this->daysLeft === null => 'Tidak bergerak',
            $this->daysLeft < 1 => 'Habis hari ini',
            $this->daysLeft > 365 => '> 1 tahun',
            default => 'Habis dalam '.(int) floor($this->daysLeft).' hari',
        };
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $orderBy = $this->orderByDate();

        return [
            'id' => $this->id,
            'sku' => $this->sku,
            'name' => $this->name,
            'category' => $this->category,
            'unit' => $this->unit,
            'is_active' => $this->active,
            'stock' => $this->stock,
            'min_stock' => $this->minStock,
            'committed' => $this->committed,
            'available' => $this->available,
            'on_order' => $this->onOrder,
            'in_production' => $this->inProduction,
            'sold' => $this->sold,
            'sold_recent' => $this->soldRecent,
            'average_per_day' => round($this->averagePerDay, 3),
            'recent_per_day' => round($this->recentPerDay, 3),
            'per_day' => round($this->perDay, 3),
            'trend' => $this->trend,
            'days_left' => $this->daysLeft === null ? null : round($this->daysLeft, 1),
            'days_left_label' => $this->daysLeftLabel(),
            'stockout_date' => $this->stockoutDate()?->toDateString(),
            'order_by_date' => $orderBy?->toDateString(),
            'order_late_days' => $orderBy && $orderBy->lt($this->today) ? (int) $orderBy->diffInDays($this->today) : 0,
            'status' => $this->status,
            'status_label' => ForecastRow::STATUSES[$this->status],
            'suggested' => $this->suggested,
            'last_sold_at' => $this->lastSoldAt?->toDateString(),
            'idle_days' => $this->idleDays,
            'is_dead' => $this->isDead,
            'cost' => $this->cost,
            'stock_value' => $this->stockValue(),
        ];
    }
}
