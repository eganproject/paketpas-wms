<?php

namespace App\Inventory;

use App\Models\Product;

/**
 * HPP barang jadi (products.cost) dengan rata-rata bergerak.
 *
 * Dipanggil oleh penerimaan pembelian dan hasil produksi, sesudah stoknya
 * masuk. $stockBefore adalah saldo layak jual sebelum barang ini masuk, jadi
 * rata-ratanya = (saldo lama x HPP lama + masuk x harga) / (saldo lama + masuk).
 * Barang tanpa HPP lama atau tanpa saldo memakai harga yang baru.
 */
class ProductCost
{
    public function receive(Product $product, int $stockBefore, float $quantity, float $unitCost): void
    {
        if ($quantity <= 0) {
            return;
        }

        // Metode HPP "ikuti batch" (FIFO/FEFO): HPP barang adalah rata-rata
        // lapisan batch yang tersisa, dan harga pokok batch ini sudah dicatat
        // saat stoknya masuk.
        $lots = app(\App\Lots\LotLedger::class);

        if ($lots->lotCosting()) {
            $lots->refreshProductCost($product->refresh());

            return;
        }

        $old = $product->cost === null ? null : (float) $product->cost;
        $stockBefore = max(0, $stockBefore);

        $cost = ($old === null || $stockBefore === 0)
            ? $unitCost
            : (($stockBefore * $old) + ($quantity * $unitCost)) / ($stockBefore + $quantity);

        $product->forceFill(['cost' => round($cost, 2)])->saveQuietly();
    }
}
