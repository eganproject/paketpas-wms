<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Laba per pesanan marketplace. Lihat docs/CHANNELS.md bagian "Laba per pesanan".
 *
 *  - channel_order_items.unit_cost   HPP satuan saat pesanan dicatat (paket =
 *    jumlah HPP isinya), supaya laba pesanan lama tidak ikut berubah saat
 *    HPP diperbarui.
 *  - channel_orders.*                potongan dari data keuangan marketplace
 *    (komisi, layanan, transaksi), ongkir yang ditanggung penjual, dan dana
 *    yang diterima; plus isian manual yang mengalahkannya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channel_order_items', function (Blueprint $table) {
            $table->decimal('unit_cost', 15, 2)->nullable();
        });

        Schema::table('channel_orders', function (Blueprint $table) {
            $table->decimal('fee_amount', 15, 2)->nullable();
            $table->decimal('shipping_cost_amount', 15, 2)->nullable();
            $table->decimal('settlement_amount', 15, 2)->nullable();
            $table->json('finance_breakdown')->nullable();
            $table->timestamp('finance_synced_at')->nullable();
            $table->string('finance_error', 255)->nullable();
            $table->decimal('manual_fee_amount', 15, 2)->nullable();
            $table->decimal('manual_shipping_cost', 15, 2)->nullable();
            $table->decimal('manual_other_cost', 15, 2)->nullable();
            $table->string('manual_note', 255)->nullable();
            $table->foreignId('manual_updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('manual_updated_at')->nullable();

            $table->index(['tenant_id', 'status', 'finance_synced_at']);
        });
    }

    public function down(): void
    {
        Schema::table('channel_orders', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'status', 'finance_synced_at']);
            $table->dropConstrainedForeignId('manual_updated_by');
            $table->dropColumn([
                'fee_amount', 'shipping_cost_amount', 'settlement_amount', 'finance_breakdown',
                'finance_synced_at', 'finance_error', 'manual_fee_amount', 'manual_shipping_cost',
                'manual_other_cost', 'manual_note', 'manual_updated_at',
            ]);
        });

        Schema::table('channel_order_items', function (Blueprint $table) {
            $table->dropColumn('unit_cost');
        });
    }
};
