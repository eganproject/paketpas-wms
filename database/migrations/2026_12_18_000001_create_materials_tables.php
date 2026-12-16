<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Modul Bahan Baku (ModuleAccess::MATERIALS).
 *
 * Bahan baku sengaja punya tabel sendiri, terpisah dari products:
 * - jumlahnya desimal (12,5 meter kain), sedangkan stok barang jual bilangan
 *   bulat dan dikirim ke marketplace;
 * - bahan tidak pernah dijual, jadi tidak boleh ikut sinkron stok toko,
 *   packing, maupun laporan penjualan.
 *
 * Multi gudang: saldo bahan per gudang di material_stocks; materials.stock
 * selalu jumlah semua gudang. Harga rata-rata satu untuk semua gudang.
 *
 * Nilai bahan memakai harga rata-rata bergerak (materials.cost). Setiap
 * perubahan saldo meninggalkan satu baris material_movements lengkap dengan
 * saldo dan nilai sesudahnya, sama seperti kartu stok barang.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('materials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('code', 50);
            $table->string('name');
            $table->string('category', 100)->nullable();
            $table->string('unit', 20);
            $table->decimal('stock', 15, 3)->default(0);
            $table->decimal('min_stock', 15, 3)->default(0);
            // Harga rata-rata bergerak per satuan.
            $table->decimal('cost', 15, 4)->default(0);
            $table->string('note')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'name']);
        });

        Schema::create('material_stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->foreignId('material_id')->constrained()->cascadeOnDelete();
            $table->decimal('stock', 15, 3)->default(0);
            $table->timestamps();

            $table->unique(['warehouse_id', 'material_id']);
            $table->index(['tenant_id', 'material_id']);
        });

        Schema::create('material_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('code', 50);
            $table->date('date');
            $table->string('reason', 30);
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            // Hanya untuk alasan "transfer": bahan keluar dari warehouse_id, masuk ke sini.
            $table->foreignId('to_warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
            $table->string('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'date']);
        });

        Schema::create('material_adjustment_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('material_adjustment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('material_id')->constrained()->restrictOnDelete();
            $table->string('direction', 3); // in | out
            $table->decimal('quantity', 15, 3);
            // Harga per satuan untuk bahan yang ditambahkan (mis. stok awal).
            $table->decimal('unit_cost', 15, 4)->nullable();
            $table->string('note')->nullable();
            $table->timestamps();
        });

        Schema::create('material_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('material_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            $table->date('date');
            $table->string('type', 3); // in | out
            $table->decimal('quantity', 15, 3);
            $table->decimal('balance_after', 15, 3);
            $table->decimal('warehouse_balance_after', 15, 3)->nullable();
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->decimal('total_cost', 15, 2)->default(0);
            $table->decimal('cost_after', 15, 4)->default(0);
            $table->nullableMorphs('reference');
            $table->string('description')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'material_id', 'id']);
            $table->index(['tenant_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('material_movements');
        Schema::dropIfExists('material_adjustment_items');
        Schema::dropIfExists('material_adjustments');
        Schema::dropIfExists('material_stocks');
        Schema::dropIfExists('materials');
    }
};
