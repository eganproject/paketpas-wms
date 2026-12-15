<?php

namespace App\Billing;

use Illuminate\Validation\ValidationException;

/**
 * Batas keras paket tercapai. Turunan ValidationException supaya halaman
 * web kembali dengan pesan, dan API menjawab 422.
 */
class PlanLimitReached extends ValidationException
{
    public static function for(string $planName, string $label, int $limit): self
    {
        return static::withMessages([
            'plan_limit' => "Batas paket {$planName} tercapai: {$label} maksimal {$limit}. Hubungi admin Paketpas untuk naik paket.",
        ]);
    }
}
