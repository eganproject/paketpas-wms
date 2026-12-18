<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Laba per pesanan (docs/LABA-PER-PESANAN.md): channel_orders.manual_voucher_amount,
 * isian manual voucher toko yang ditanggung penjual.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channel_orders', function (Blueprint $table) {
            $table->decimal('manual_voucher_amount', 15, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('channel_orders', function (Blueprint $table) {
            $table->dropColumn('manual_voucher_amount');
        });
    }
};
