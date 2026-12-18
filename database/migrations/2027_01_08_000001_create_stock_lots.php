<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Batch (lot) & tanggal kedaluwarsa. Lihat docs/BATCH-KEDALUWARSA.md.
 *
 *  - stock_lots            saldo layak jual & karantina tiap batch, per gudang.
 *                          Jumlah semua batch satu barang di satu gudang selalu
 *                          <= saldo gudangnya; sisanya "tanpa batch" (stok dari
 *                          sebelum modul dinyalakan).
 *  - stock_lot_movements   jejak setiap perubahan saldo batch (kartu stok batch).
 *  - inbound_items         kode batch, tanggal kedaluwarsa, harga pokok per unit.
 *  - return_receipt_items  kode batch & kedaluwarsa barang retur (opsional).
 *  - damaged_disposal_items.lot_id  batch asal yang dikeluarkan (opsional).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_lots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('lot_code', 60);
            $table->date('expiry_date')->nullable();
            // Kapan batch pertama kali masuk: dasar urutan FIFO/LIFO. Ikut
            // terbawa saat batch pindah gudang.
            $table->timestamp('received_at');
            // Harga pokok per unit batch ini (lapisan biaya FIFO).
            $table->decimal('unit_cost', 15, 4)->nullable();
            $table->integer('stock')->default(0);
            $table->integer('damaged_stock')->default(0);
            $table->nullableMorphs('source');
            $table->timestamps();

            $table->unique(['warehouse_id', 'product_id', 'lot_code']);
            $table->index(['tenant_id', 'expiry_date']);
            $table->index(['tenant_id', 'product_id']);
        });

        Schema::create('stock_lot_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('lot_id')->constrained('stock_lots')->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('bucket', 10)->default('good');
            $table->integer('quantity');
            $table->integer('balance_after');
            $table->decimal('unit_cost', 15, 4)->nullable();
            $table->nullableMorphs('reference');
            $table->string('description')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['lot_id', 'id']);
            $table->index(['tenant_id', 'product_id']);
        });

        Schema::table('inbound_items', function (Blueprint $table) {
            $table->string('lot_code', 60)->nullable();
            $table->date('expiry_date')->nullable();
            $table->decimal('unit_cost', 15, 4)->nullable();
        });

        Schema::table('return_receipt_items', function (Blueprint $table) {
            $table->string('lot_code', 60)->nullable();
            $table->date('expiry_date')->nullable();
        });

        Schema::table('damaged_disposal_items', function (Blueprint $table) {
            $table->foreignId('lot_id')->nullable()->constrained('stock_lots')->nullOnDelete();
        });

        $this->addPermissions();
    }

    private function addPermissions(): void
    {
        $permissions = [
            'lots.view' => ['Melihat batch & tanggal kedaluwarsa', 'Batch & Kedaluwarsa'],
            'lots.manage' => ['Mengubah kode batch & tanggal kedaluwarsa, mengatur metode FIFO/LIFO/FEFO', 'Batch & Kedaluwarsa'],
        ];
        $now = now();

        foreach ($permissions as $slug => [$name, $group]) {
            DB::table('permissions')->updateOrInsert(
                ['slug' => $slug],
                ['name' => $name, 'group' => $group, 'updated_at' => $now, 'created_at' => $now],
            );
        }

        $ids = DB::table('permissions')->whereIn('slug', array_keys($permissions))->pluck('id', 'slug');

        foreach (DB::table('roles')->get(['id', 'slug', 'is_super_admin']) as $role) {
            $grant = $role->is_super_admin || $role->slug === 'admin'
                ? $ids
                : ($role->slug === 'staff-gudang' ? $ids->only(['lots.view']) : collect());

            foreach ($grant as $permissionId) {
                DB::table('permission_role')->updateOrInsert(['role_id' => $role->id, 'permission_id' => $permissionId]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('slug', ['lots.view', 'lots.manage'])->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();

        Schema::table('damaged_disposal_items', fn (Blueprint $table) => $table->dropConstrainedForeignId('lot_id'));
        Schema::table('return_receipt_items', fn (Blueprint $table) => $table->dropColumn(['lot_code', 'expiry_date']));
        Schema::table('inbound_items', fn (Blueprint $table) => $table->dropColumn(['lot_code', 'expiry_date', 'unit_cost']));
        Schema::dropIfExists('stock_lot_movements');
        Schema::dropIfExists('stock_lots');
    }
};
