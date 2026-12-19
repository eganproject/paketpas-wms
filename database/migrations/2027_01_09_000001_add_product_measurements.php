<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Berat, dimensi, dan CBM. Lihat docs/BERAT-DIMENSI.md.
 *
 *  - products.weight_grams, length_cm, width_cm, height_cm sudah ada (dibuat
 *    modul Salin Produk) dan kini menjadi data master per pcs/varian.
 *  - products.carton_*: berat & ukuran satu koli/karton induk dari pemasok
 *    (melengkapi units_per_carton).
 *  - warehouse_locations.max_cbm / max_weight_kg: kapasitas rak (modul Lokasi
 *    Rak). Kosong = tidak dibatasi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedInteger('carton_weight_grams')->nullable();
            $table->unsignedSmallInteger('carton_length_cm')->nullable();
            $table->unsignedSmallInteger('carton_width_cm')->nullable();
            $table->unsignedSmallInteger('carton_height_cm')->nullable();
        });

        Schema::table('warehouse_locations', function (Blueprint $table) {
            $table->decimal('max_cbm', 10, 4)->nullable();
            $table->decimal('max_weight_kg', 10, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['carton_weight_grams', 'carton_length_cm', 'carton_width_cm', 'carton_height_cm']);
        });

        Schema::table('warehouse_locations', function (Blueprint $table) {
            $table->dropColumn(['max_cbm', 'max_weight_kg']);
        });
    }
};
