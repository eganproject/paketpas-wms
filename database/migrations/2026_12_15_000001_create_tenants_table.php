<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant = satu klien yang memakai Paketpas. Semua data yang sudah ada
 * sebelum multi-tenant adalah milik klien pertama, jadi tenant #1 selalu
 * dibuat di sini.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->boolean('is_active')->default(true);
            // SHA-256 dari token API stok milik tenant (token aslinya tidak disimpan).
            $table->string('stock_api_token_hash', 64)->nullable()->unique();
            $table->timestamps();
        });

        DB::table('tenants')->insert([
            'id' => 1,
            'name' => 'Tenant 1',
            'slug' => 'tenant-1',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // PostgreSQL: sequence harus melompati id yang diisi manual.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SELECT setval(pg_get_serial_sequence('tenants', 'id'), (SELECT MAX(id) FROM tenants))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
