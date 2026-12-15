<?php

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;

/**
 * Paket CONTOH. Harga Rp 0 dan nonaktif: tidak bisa dipilih untuk klien
 * sampai admin platform mengisi harga sebenarnya dan menyalakannya di
 * halaman Paket. Batas hanya titik awal.
 *
 *   php artisan db:seed --class=PlanSeeder
 */
class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            ['code' => 'dasar', 'name' => 'Dasar (contoh)', 'sort_order' => 1,
                'max_stores' => 2, 'max_users' => 5, 'max_orders_per_month' => 3000, 'max_skus' => 500],
            ['code' => 'bisnis', 'name' => 'Bisnis (contoh)', 'sort_order' => 2,
                'max_stores' => 5, 'max_users' => 15, 'max_orders_per_month' => 15000, 'max_skus' => 3000],
            ['code' => 'pro', 'name' => 'Pro (contoh)', 'sort_order' => 3,
                'max_stores' => null, 'max_users' => null, 'max_orders_per_month' => null, 'max_skus' => null,
                // Contoh: hanya paket teratas yang membuka Absensi & Karyawan.
                'modules' => ['attendance']],
        ];

        foreach ($plans as $plan) {
            // Paket yang sudah ada tidak ditimpa (harganya mungkin sudah diisi).
            Plan::query()->firstOrCreate(['code' => $plan['code']], $plan + [
                'description' => 'Paket contoh. Isi harga sebenarnya sebelum diaktifkan.',
                'price_monthly' => 0,
                'price_yearly' => 0,
                'is_active' => false,
            ]);
        }
    }
}
