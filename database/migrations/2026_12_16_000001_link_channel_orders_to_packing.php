<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Packing langsung dari pesanan toko. Lihat docs/FULFILLMENT.md.
 *
 *  - shipment_orders.shipment_import_id boleh kosong: pesanan gudang kini
 *    juga dibuat dari pesanan Shopee/TikTok yang ditarik lewat API, tanpa
 *    berkas import. Resi hasil import lama tidak berubah.
 *  - channel_orders.shipment_order_id unik: satu pesanan gudang hanya milik
 *    satu pesanan toko, jadi stoknya tidak pernah dihitung dua kali.
 *  - channel_orders.shipping_*: hasil "Atur kirim" dan label resi dari
 *    marketplace (di balik saklar CHANNEL_SHIPPING_ENABLED).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipment_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('shipment_import_id')->nullable()->change();
        });

        Schema::table('channel_orders', function (Blueprint $table) {
            $table->unique('shipment_order_id');
            $table->timestamp('shipping_arranged_at')->nullable();
            $table->string('shipping_error', 255)->nullable();
            $table->string('label_path')->nullable();
            $table->timestamp('label_fetched_at')->nullable();
        });
    }

    public function down(): void
    {
        // Pesanan gudang dari toko tidak punya berkas import. Kolomnya tidak
        // bisa dikembalikan menjadi wajib tanpa menghapus pesanan itu, jadi
        // rollback ditolak dengan pesan yang jelas daripada membuang data.
        $fromShops = DB::table('shipment_orders')->whereNull('shipment_import_id')->count();

        if ($fromShops > 0) {
            throw new RuntimeException(
                "Rollback ditolak: {$fromShops} pesanan gudang berasal dari toko (tanpa berkas import). "
                .'Selesaikan atau pindahkan dulu pesanan itu sebelum mengembalikan migrasi ini.'
            );
        }

        Schema::table('channel_orders', function (Blueprint $table) {
            $table->dropUnique(['shipment_order_id']);
            $table->dropColumn(['shipping_arranged_at', 'shipping_error', 'label_path', 'label_fetched_at']);
        });

        Schema::table('shipment_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('shipment_import_id')->nullable(false)->change();
        });
    }
};
