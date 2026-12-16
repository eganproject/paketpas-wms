<?php

namespace App\Support\Frontend;

use App\Models\StockMovement;
use Illuminate\Support\Carbon;

/**
 * Saldo harian beberapa barang untuk grafik mini di tampilan Next.js.
 *
 * Satu kueri untuk seluruh halaman: jumlah mutasi stok baik per barang per
 * hari, lalu saldo setiap hari dihitung mundur dari saldo sekarang. Paket
 * tidak punya mutasi, jadi tidak diberi grafik.
 */
class StockTrend
{
    /**
     * @param  iterable<\App\Models\Product>  $products
     * @return array<int, list<int>> id barang => saldo akhir tiap hari, lama → baru
     */
    public static function forProducts(iterable $products, int $days = 14): array
    {
        $stock = [];

        foreach ($products as $product) {
            if (! $product->isBundle()) {
                $stock[$product->id] = (int) $product->stock;
            }
        }

        if ($stock === []) {
            return [];
        }

        $today = Carbon::today();
        $start = $today->copy()->subDays($days - 1);

        $rows = StockMovement::query()
            ->whereIn('product_id', array_keys($stock))
            ->where('bucket', StockMovement::BUCKET_GOOD)
            ->where('created_at', '>=', $start)
            ->selectRaw('product_id, DATE(created_at) as day, SUM(quantity) as total')
            ->groupBy('product_id', 'day')
            ->toBase()
            ->get();

        $changes = [];
        foreach ($rows as $row) {
            $changes[(int) $row->product_id][(string) $row->day] = (int) $row->total;
        }

        $out = [];
        foreach ($stock as $id => $balance) {
            $series = [];
            for ($i = 0; $i < $days; $i++) {
                $day = $today->copy()->subDays($i)->toDateString();
                // Saldo akhir hari ini = saldo sekarang; hari sebelumnya =
                // saldo sesudahnya dikurangi mutasi hari sesudahnya.
                $series[] = $balance;
                $balance -= $changes[$id][$day] ?? 0;
            }
            $out[$id] = array_reverse($series);
        }

        return $out;
    }
}
