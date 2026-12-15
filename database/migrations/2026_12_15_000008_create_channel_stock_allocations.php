<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Alokasi stok per toko. Lihat docs/CHANNELS.md bagian "Alokasi stok".
 *
 *  - channel_accounts.stock_allocation_mode/value   jatah bawaan toko untuk
 *    semua SKU: kosong = ikut sisa bersama, "percent" = persen stok
 *    tersedia, "fixed" = jumlah tetap per SKU.
 *  - channel_stock_allocations   jatah satu SKU di satu toko, mengalahkan
 *    jatah bawaan toko itu.
 *
 * Tanpa baris dan tanpa jatah bawaan, stok yang dikirim sama persis
 * seperti sebelum migrasi ini.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channel_accounts', function (Blueprint $table) {
            $table->string('stock_allocation_mode', 10)->nullable();
            $table->unsignedInteger('stock_allocation_value')->nullable();
        });

        Schema::create('channel_stock_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('channel_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('mode', 10); // percent | fixed
            $table->unsignedInteger('value');
            $table->timestamps();

            $table->unique(['channel_account_id', 'product_id']);
            $table->index(['tenant_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_stock_allocations');

        Schema::table('channel_accounts', function (Blueprint $table) {
            $table->dropColumn(['stock_allocation_mode', 'stock_allocation_value']);
        });
    }
};
