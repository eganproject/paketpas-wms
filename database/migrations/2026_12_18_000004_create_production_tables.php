<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Modul Produksi (ModuleAccess::PRODUCTION), sengaja sederhana:
 *
 *  - boms: satu resep per barang jadi, isinya bahan per N unit hasil.
 *  - production_orders: Draft -> Proses (bahan sudah keluar gudang = WIP)
 *    -> Selesai (hasil masuk stok) atau Batal (bahan kembali).
 *  - Saat selesai dicatat: hasil bagus (stok layak jual), hasil cacat (stok
 *    rusak), sisa bahan yang kembali ke gudang, dan scrap bahan yang dibuang.
 *  - HPP hasil = (nilai bahan terpakai + biaya tambahan) / hasil bagus,
 *    dibagi ke tiap barang jadi menurut nilai resepnya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('boms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('output_quantity')->default(1);
            // Biaya tambahan per unit hasil (ongkos jahit, sablon, dsb.).
            $table->decimal('extra_cost', 15, 2)->default(0);
            $table->string('note')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'product_id']);
        });

        Schema::create('bom_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('bom_id')->constrained()->cascadeOnDelete();
            $table->foreignId('material_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 15, 4);
            $table->timestamps();
        });

        Schema::create('production_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('code', 50);
            // Gudang produksi: bahan keluar dari sini dan hasil masuk ke sini.
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            $table->date('date');
            $table->date('target_date')->nullable();
            $table->string('status', 20)->default('draft'); // draft|in_progress|completed|cancelled
            $table->string('note', 1000)->nullable();
            $table->decimal('extra_cost', 15, 2)->default(0);
            $table->decimal('material_cost', 15, 2)->default(0);
            $table->decimal('total_cost', 15, 2)->default(0);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->date('completed_date')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('production_order_outputs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('production_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('planned_quantity');
            $table->unsignedInteger('good_quantity')->default(0);
            $table->unsignedInteger('reject_quantity')->default(0);
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->decimal('total_cost', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('production_order_materials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('production_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('material_id')->constrained()->restrictOnDelete();
            $table->decimal('planned_quantity', 15, 3)->default(0);
            $table->decimal('issued_quantity', 15, 3)->default(0);
            $table->decimal('returned_quantity', 15, 3)->default(0);
            $table->decimal('scrap_quantity', 15, 3)->default(0);
            // Nilai bahan yang keluar ke produksi (rata-rata saat keluar).
            $table->decimal('issued_cost', 15, 2)->default(0);
            $table->decimal('returned_cost', 15, 2)->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_order_materials');
        Schema::dropIfExists('production_order_outputs');
        Schema::dropIfExists('production_orders');
        Schema::dropIfExists('bom_items');
        Schema::dropIfExists('boms');
    }
};
