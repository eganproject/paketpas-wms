<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Perbaikan harga baris pesanan marketplace. Sebelumnya unit_price diisi harga
 * SETELAH diskon, sementara discount_amount juga berisi diskon baris, sehingga
 * penjualan = harga × jumlah − diskon terpotong dua kali (Laba per Pesanan dan
 * omzet Ringkasan Bisnis jadi terlalu kecil). Kini unit_price = harga asli.
 * Baris lama dinaikkan sebesar diskon per unit, dan nilai baris pesanan gudang
 * (shipment_order_items.amount) yang dibuat darinya ikut dibetulkan.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('channel_order_items')
            ->where('discount_amount', '>', 0)
            ->where('quantity', '>', 0)
            ->whereNotNull('unit_price')
            ->orderBy('id')
            ->chunkById(500, function ($items) {
                foreach ($items as $item) {
                    $discount = (float) $item->discount_amount;
                    $paid = round((float) $item->unit_price * $item->quantity, 2);

                    DB::table('channel_order_items')->where('id', $item->id)->update([
                        'unit_price' => round(($paid + $discount) / $item->quantity, 2),
                    ]);

                    $shipmentId = DB::table('channel_orders')->where('id', $item->channel_order_id)->value('shipment_order_id');
                    if ($shipmentId === null) {
                        continue;
                    }

                    // Nilai lama = yang dibayar − diskon.
                    $row = DB::table('shipment_order_items')
                        ->where('shipment_order_id', $shipmentId)
                        ->where('quantity', $item->quantity)
                        ->where('amount', round($paid - $discount, 2))
                        ->when($item->product_id, fn ($q, $id) => $q->where('product_id', $id))
                        ->value('id');

                    if ($row !== null) {
                        DB::table('shipment_order_items')->where('id', $row)->update(['amount' => $paid]);
                    }
                }
            });
    }

    public function down(): void
    {
        // Data lama yang salah tidak dikembalikan.
    }
};
