<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Modul Akuntansi (ModuleAccess::ACCOUNTING).
 *
 * - accounts: bagan akun per klien. system_key menandai akun yang dipakai
 *   jurnal otomatis (persediaan, utang usaha, penjualan, HPP, gaji, ...);
 *   kode dan nama bebas diubah klien. Bagan bawaan dibuat saat pertama
 *   dipakai (App\Accounting\AccountChart).
 * - journal_entries + journal_lines: jurnal umum. Jurnal otomatis menunjuk
 *   dokumen asalnya (source) + purpose, dan dibuat ulang (bukan ditumpuk)
 *   setiap dokumennya berubah, jadi selalu cocok dengan dokumennya.
 * - stock_movements.unit_cost: HPP barang saat mutasi terjadi, supaya nilai
 *   jurnal persediaan tidak berubah saat HPP barang naik/turun kemudian.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('code', 20);
            $table->string('name');
            $table->string('type', 20); // asset|liability|equity|revenue|expense
            $table->string('system_key', 50)->nullable();
            $table->string('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->unique(['tenant_id', 'system_key']);
        });

        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('code', 50);
            $table->date('date');
            $table->string('description');
            $table->nullableMorphs('source');
            $table->string('purpose', 30)->default('default');
            $table->boolean('is_manual')->default(false);
            $table->decimal('total', 15, 2)->default(0);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'date']);
            $table->index(['source_type', 'source_id', 'purpose']);
        });

        Schema::create('journal_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('journal_entry_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->date('date');
            $table->decimal('debit', 15, 2)->default(0);
            $table->decimal('credit', 15, 2)->default(0);
            $table->string('memo')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'account_id', 'date']);
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->decimal('unit_cost', 15, 2)->nullable()->after('balance_after');
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropColumn('unit_cost');
        });
        Schema::dropIfExists('journal_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('accounts');
    }
};
