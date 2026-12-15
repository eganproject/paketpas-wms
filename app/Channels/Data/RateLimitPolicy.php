<?php

namespace App\Channels\Data;

/**
 * Anggaran panggilan API per toko per menit, per jenis pekerjaan. Sengaja
 * jauh di bawah batas resmi marketplace: Shopee menandai "abnormal API
 * behavior" walau batas resminya belum terlewati.
 */
final class RateLimitPolicy
{
    /**
     * @param  array<string, int>  $perMinute  mis. ['orders' => 10, 'stock' => 10]
     */
    public function __construct(
        public readonly array $perMinute,
        public readonly int $defaultPerMinute = 10,
    ) {
    }

    public function for(string $operation): int
    {
        return max(1, $this->perMinute[$operation] ?? $this->defaultPerMinute);
    }
}
