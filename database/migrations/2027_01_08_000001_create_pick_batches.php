<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Picking gelombang (batch picking). Lihat docs/PICKING-GELOMBANG.md.
 *
 *  - pick_batches        satu gelombang: banyak pesanan diambil sekali jalan.
 *  - pick_batch_orders   pesanan di gelombang itu, dengan nomor slot sortir.
 *  - pick_batch_lines    isi tiap pesanan (paket sudah dipecah) + jumlah tersortir.
 *  - pick_batch_items    daftar ambil: barang per lokasi, urut jalur, jumlah diambil/kurang.
 *
 * Stok tidak bergerak di sini. Picking hanya memindahkan barang dari rak ke
 * meja sortir; stok berkurang tetap saat Serah Terima, seperti sebelumnya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pick_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('code', 30);
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->string('status', 20)->default('picking');
            $table->text('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('picker_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sorter_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('picked_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('pick_batch_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('pick_batch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shipment_order_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('slot');
            $table->timestamp('sorted_at')->nullable();
            $table->timestamps();

            $table->unique(['pick_batch_id', 'shipment_order_id']);
            $table->index('shipment_order_id');
        });

        Schema::create('pick_batch_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('pick_batch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pick_batch_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('sorted_quantity')->default(0);

            $table->index(['pick_batch_id', 'product_id']);
        });

        Schema::create('pick_batch_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('pick_batch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->nullable()->constrained('warehouse_locations')->nullOnDelete();
            // Kode lokasi saat gelombang dibuat, atau teks Lokasi Rak di master
            // barang bila modul Lokasi Rak mati.
            $table->string('location_code', 50)->nullable();
            $table->unsignedInteger('sequence')->default(0);
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('picked_quantity')->default(0);
            $table->unsignedInteger('short_quantity')->default(0);

            $table->index(['pick_batch_id', 'sequence']);
        });

        $this->addPermissions();
    }

    private function addPermissions(): void
    {
        $permissions = [
            'pick-batches.view' => ['Melihat picking gelombang', 'Picking Gelombang'],
            'pick-batches.create' => ['Membuat & membatalkan gelombang', 'Picking Gelombang'],
            'pick-batches.pick' => ['Mengambil barang & menyortir ke pesanan (scan di HP)', 'Picking Gelombang'],
        ];
        $now = now();

        foreach ($permissions as $slug => [$name, $group]) {
            DB::table('permissions')->updateOrInsert(
                ['slug' => $slug],
                ['name' => $name, 'group' => $group, 'updated_at' => $now, 'created_at' => $now],
            );
        }

        $ids = DB::table('permissions')->whereIn('slug', array_keys($permissions))->pluck('id', 'slug');
        $staffSlugs = ['pick-batches.view', 'pick-batches.create', 'pick-batches.pick'];

        foreach (DB::table('roles')->get(['id', 'slug', 'is_super_admin']) as $role) {
            $grant = $role->is_super_admin || $role->slug === 'admin'
                ? $ids
                : ($role->slug === 'staff-gudang' ? $ids->only($staffSlugs) : collect());

            foreach ($grant as $permissionId) {
                DB::table('permission_role')->updateOrInsert(['role_id' => $role->id, 'permission_id' => $permissionId]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('slug', [
            'pick-batches.view', 'pick-batches.create', 'pick-batches.pick',
        ])->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();

        Schema::dropIfExists('pick_batch_items');
        Schema::dropIfExists('pick_batch_lines');
        Schema::dropIfExists('pick_batch_orders');
        Schema::dropIfExists('pick_batches');
    }
};
