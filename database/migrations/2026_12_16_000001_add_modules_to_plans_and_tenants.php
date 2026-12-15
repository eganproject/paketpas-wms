<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Modul per paket (docs/BILLING.md, "Modul per paket").
 *
 * - plans.modules: daftar kode modul yang dibuka paket itu, mis.
 *   ["attendance"]. Kosong = paket tanpa modul tambahan.
 * - tenants.module_overrides: setelan manual admin platform per klien,
 *   mis. {"attendance": true}. Kunci yang tidak ada = ikut paket.
 *
 * Tenant 1 (data sebelum Paketpas multi-tenant) dikunci "selalu aktif"
 * untuk Absensi & Karyawan, supaya absensi yang sudah berjalan tidak
 * tertutup bila kelak tenant 1 diberi langganan. Bisa diubah di halaman
 * Klien. Tidak ada data yang dihapus, naik maupun turun.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->json('modules')->nullable()->after('max_skus');
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->json('module_overrides')->nullable()->after('is_active');
        });

        DB::table('tenants')->where('id', 1)->update([
            'module_overrides' => json_encode(['attendance' => true]),
        ]);
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('module_overrides');
        });

        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn('modules');
        });
    }
};
