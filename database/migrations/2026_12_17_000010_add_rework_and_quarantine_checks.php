<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stok karantina: rakit ulang dan pemeriksaan kondisi retur.
 *
 * - damaged_disposal_outputs: hasil dokumen Rakit Ulang. Bahan diambil dari
 *   stok karantina (baris damaged_disposal_items), hasilnya masuk stok layak
 *   jual dan boleh berupa SKU lain.
 * - return_receipts.condition_pending: draf retur yang isinya disiapkan
 *   mesin (dari retur marketplace atau dari scan di stasiun retur) dan
 *   kondisi barangnya belum dinilai orang. Tidak boleh diproses sebelum
 *   diperiksa, supaya barang rusak tidak terbaca layak jual hanya karena
 *   isian bawaannya "semua layak jual".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('damaged_disposal_outputs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('damaged_disposal_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->string('note')->nullable();

            $table->unique(['damaged_disposal_id', 'product_id']);
            $table->index('tenant_id');
        });

        Schema::table('return_receipts', function (Blueprint $table) {
            $table->boolean('condition_pending')->default(false)->after('resi_verified_at');
        });

        // Draf yang sudah telanjur disiapkan otomatis dari retur marketplace
        // ikut ditahan sampai kondisinya diperiksa.
        DB::table('return_receipts')
            ->where('status', 'draft')
            ->whereIn('id', DB::table('channel_returns')->whereNotNull('return_receipt_id')->select('return_receipt_id'))
            ->update(['condition_pending' => true]);
    }

    public function down(): void
    {
        Schema::table('return_receipts', function (Blueprint $table) {
            $table->dropColumn('condition_pending');
        });

        Schema::dropIfExists('damaged_disposal_outputs');
    }
};
