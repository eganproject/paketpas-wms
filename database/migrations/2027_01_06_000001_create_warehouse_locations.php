<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lokasi rak di dalam gudang. Lihat docs/LOKASI-RAK.md.
 *
 *  - warehouse_locations   master lokasi (rak/bin) per gudang, kode unik per gudang.
 *  - location_stocks       saldo layak jual & karantina tiap barang di tiap lokasi.
 *                          Selalu <= saldo gudangnya; sisanya "belum ditempatkan".
 *  - location_movements    jejak setiap perubahan saldo lokasi (kartu stok lokasi).
 *  - location_moves(+items)  dokumen putaway & pindah antar lokasi.
 *  - inbound_items.location_id   lokasi simpan barang masuk (putaway langsung).
 *  - stock_opnames.location_id   opname per lokasi rak.
 *
 * Data lama: kolom teks products.location (Lokasi Rak di master barang)
 * dijadikan master lokasi di gudang default tiap tenant, dan saldo barang di
 * gudang default ditempatkan di lokasi itu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouse_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->string('code', 50);
            $table->string('zone', 50)->nullable();
            $table->string('name', 100)->nullable();
            $table->string('type', 20)->default('storage');
            $table->unsignedInteger('pick_sequence')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['warehouse_id', 'code']);
            $table->index(['tenant_id', 'warehouse_id', 'is_active']);
        });

        Schema::create('location_stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained('warehouse_locations')->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->integer('stock')->default(0);
            $table->integer('damaged_stock')->default(0);
            $table->timestamps();

            $table->unique(['location_id', 'product_id']);
            $table->index(['warehouse_id', 'product_id']);
            $table->index(['tenant_id', 'product_id']);
        });

        Schema::create('location_moves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('code', 30);
            $table->date('date');
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->string('kind', 20)->default('move');
            $table->text('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'date']);
        });

        Schema::create('location_move_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_move_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('from_location_id')->nullable()->constrained('warehouse_locations')->restrictOnDelete();
            $table->foreignId('to_location_id')->nullable()->constrained('warehouse_locations')->restrictOnDelete();
            $table->string('bucket', 10)->default('good');
            $table->unsignedInteger('quantity');

            $table->index('tenant_id');
        });

        Schema::create('location_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained('warehouse_locations')->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('bucket', 10)->default('good');
            $table->integer('quantity');
            $table->integer('balance_after');
            $table->nullableMorphs('reference');
            $table->string('description')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['location_id', 'id']);
            $table->index(['tenant_id', 'product_id']);
        });

        Schema::table('inbound_items', function (Blueprint $table) {
            $table->foreignId('location_id')->nullable()->constrained('warehouse_locations')->nullOnDelete();
        });

        Schema::table('stock_opnames', function (Blueprint $table) {
            $table->foreignId('location_id')->nullable()->constrained('warehouse_locations')->nullOnDelete();
        });

        $this->addPermissions();
        $this->backfillFromProductLocation();
    }

    private function addPermissions(): void
    {
        $permissions = [
            'locations.view' => ['Melihat lokasi rak dan isinya', 'Lokasi Rak'],
            'locations.manage' => ['Menambah & mengubah lokasi rak, cetak label lokasi', 'Lokasi Rak'],
            'location-moves.view' => ['Melihat putaway & pindah lokasi', 'Lokasi Rak'],
            'location-moves.create' => ['Putaway & memindah barang antar lokasi rak', 'Lokasi Rak'],
        ];
        $now = now();

        foreach ($permissions as $slug => [$name, $group]) {
            DB::table('permissions')->updateOrInsert(
                ['slug' => $slug],
                ['name' => $name, 'group' => $group, 'updated_at' => $now, 'created_at' => $now],
            );
        }

        $ids = DB::table('permissions')->whereIn('slug', array_keys($permissions))->pluck('id', 'slug');
        $staffSlugs = ['locations.view', 'location-moves.view', 'location-moves.create'];

        foreach (DB::table('roles')->get(['id', 'slug', 'is_super_admin']) as $role) {
            $grant = $role->is_super_admin || $role->slug === 'admin'
                ? $ids
                : ($role->slug === 'staff-gudang' ? $ids->only($staffSlugs) : collect());

            foreach ($grant as $permissionId) {
                DB::table('permission_role')->updateOrInsert(['role_id' => $role->id, 'permission_id' => $permissionId]);
            }
        }
    }

    /**
     * Lokasi Rak yang sudah diisi di master barang (teks bebas) menjadi master
     * lokasi di gudang default, dan saldo gudang default barang itu ditempatkan
     * di sana. Barang tanpa isian tetap "belum ditempatkan".
     */
    private function backfillFromProductLocation(): void
    {
        $now = now();

        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            $warehouseId = DB::table('warehouses')->where('tenant_id', $tenantId)->where('is_default', true)->value('id');

            if (! $warehouseId) {
                continue;
            }

            $products = DB::table('products')
                ->where('tenant_id', $tenantId)
                ->whereNotNull('location')
                ->where('location', '!=', '')
                ->where('type', 'single')
                ->get(['id', 'location', 'stock']);

            if ($products->isEmpty()) {
                continue;
            }

            $codes = [];

            foreach ($products as $product) {
                $code = mb_substr(mb_strtoupper(trim((string) $product->location)), 0, 50);

                if ($code === '') {
                    continue;
                }

                $codes[$code] ??= DB::table('warehouse_locations')->insertGetId([
                    'tenant_id' => $tenantId,
                    'warehouse_id' => $warehouseId,
                    'code' => $code,
                    'type' => 'storage',
                    'pick_sequence' => 0,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                // Saldo gudang default = baris warehouse_stocks + selisih total
                // yang belum tercatat per gudang (milik gudang default).
                $rows = DB::table('warehouse_stocks')->where('product_id', $product->id)->get(['warehouse_id', 'stock']);
                $mine = (int) ($rows->firstWhere('warehouse_id', $warehouseId)->stock ?? 0);
                $units = $mine + ((int) $product->stock - (int) $rows->sum('stock'));

                if ($units <= 0) {
                    continue;
                }

                DB::table('location_stocks')->insert([
                    'tenant_id' => $tenantId,
                    'warehouse_id' => $warehouseId,
                    'location_id' => $codes[$code],
                    'product_id' => $product->id,
                    'stock' => $units,
                    'damaged_stock' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('location_movements')->insert([
                    'tenant_id' => $tenantId,
                    'warehouse_id' => $warehouseId,
                    'location_id' => $codes[$code],
                    'product_id' => $product->id,
                    'bucket' => 'good',
                    'quantity' => $units,
                    'balance_after' => $units,
                    'description' => 'Saldo awal dari Lokasi Rak di master barang',
                    'created_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('slug', [
            'locations.view', 'locations.manage', 'location-moves.view', 'location-moves.create',
        ])->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();

        Schema::table('stock_opnames', fn (Blueprint $table) => $table->dropConstrainedForeignId('location_id'));
        Schema::table('inbound_items', fn (Blueprint $table) => $table->dropConstrainedForeignId('location_id'));
        Schema::dropIfExists('location_movements');
        Schema::dropIfExists('location_move_items');
        Schema::dropIfExists('location_moves');
        Schema::dropIfExists('location_stocks');
        Schema::dropIfExists('warehouse_locations');
    }
};
