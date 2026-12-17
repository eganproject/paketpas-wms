<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Daftar opsi variasi per produk induk, seperti di Seller Centre marketplace.
 *
 * options menyimpan urutan opsi tiap variasi dan foto per opsi variasi
 * pertama: {"option1": [{"value": "Merah", "image_path": "..."}], "option2": [{"value": "L"}]}.
 *
 * Hanya menambah kolom. Induk lama (options kosong) tetap bekerja: opsinya
 * dibaca dari varian yang sudah ada, urut sesuai waktu dibuat. Stok dan SKU
 * varian tidak disentuh.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_groups', function (Blueprint $table) {
            $table->json('options')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('product_groups', function (Blueprint $table) {
            $table->dropColumn('options');
        });
    }
};
