<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multi gudang. Lihat docs/MULTI-GUDANG.md.
 *
 *  - warehouses           daftar gudang per tenant; tepat satu is_default.
 *  - warehouse_stocks     saldo layak jual & rusak tiap barang di tiap gudang.
 *                         products.stock/damaged_stock tetap ada dan selalu
 *                         sama dengan jumlah semua gudang (diperbarui oleh
 *                         StockService::move), jadi laporan, API stok, dan
 *                         ketersediaan paket yang membaca total tidak berubah.
 *  - warehouse_id         pada setiap dokumen yang menggerakkan stok, pada
 *                         stock_movements (plus saldo gudang sesudahnya), dan
 *                         pada shipment_orders (gudang pengirim pesanan).
 *  - channel_accounts.stock_warehouse_id   sumber stok yang dikirim ke toko:
 *                         kosong = jumlah semua gudang.
 *  - stock_transfers(+items)   pindah stok antar gudang.
 *
 * Data lama: tiap tenant mendapat satu gudang default "Gudang Utama"; semua
 * saldo, dokumen, dan mutasi lama dimasukkan ke gudang itu.
 */
return new class extends Migration
{
    /** Dokumen yang menggerakkan stok di satu gudang. */
    private const DOCUMENTS = [
        'inbounds', 'outbounds', 'return_receipts', 'stock_adjustments',
        'stock_opnames', 'damaged_disposals', 'product_imports', 'shipment_orders',
        'stock_movements',
    ];

    public function up(): void
    {
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('code', 20);
            $table->string('name');
            $table->string('address')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'is_default']);
        });

        Schema::create('warehouse_stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->integer('stock')->default(0);
            $table->integer('damaged_stock')->default(0);
            $table->timestamps();

            $table->unique(['warehouse_id', 'product_id']);
            $table->index(['tenant_id', 'product_id']);
        });

        foreach (self::DOCUMENTS as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->foreignId('warehouse_id')->nullable()->constrained()->restrictOnDelete();

                if ($name === 'stock_movements') {
                    // Saldo gudang ini sesudah mutasi; balance_after tetap
                    // saldo total semua gudang (kartu stok total).
                    $table->integer('warehouse_balance_after')->nullable();
                    $table->index(['warehouse_id', 'product_id']);
                }
            });
        }

        Schema::table('channel_accounts', function (Blueprint $table) {
            $table->foreignId('stock_warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
        });

        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('code', 30);
            $table->date('date');
            $table->foreignId('from_warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('to_warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->string('status', 20)->default('draft');
            $table->text('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'date']);
        });

        Schema::create('stock_transfer_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('stock_transfer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->timestamps();

            $table->index('tenant_id');
        });

        $this->backfill();
        $this->addPermissions();
    }

    /** Satu gudang default per tenant; semua data lama masuk ke sana. */
    private function backfill(): void
    {
        $now = now();

        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            $warehouseId = DB::table('warehouses')->insertGetId([
                'tenant_id' => $tenantId,
                'code' => 'UTAMA',
                'name' => 'Gudang Utama',
                'is_default' => true,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('products')
                ->where('tenant_id', $tenantId)
                ->where(fn ($q) => $q->where('stock', '!=', 0)->orWhere('damaged_stock', '!=', 0))
                ->select(['id', 'stock', 'damaged_stock'])
                ->orderBy('id')
                ->chunk(500, function ($products) use ($tenantId, $warehouseId, $now) {
                    DB::table('warehouse_stocks')->insert($products->map(fn ($p) => [
                        'tenant_id' => $tenantId,
                        'warehouse_id' => $warehouseId,
                        'product_id' => $p->id,
                        'stock' => (int) $p->stock,
                        'damaged_stock' => (int) $p->damaged_stock,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all());
                });

            foreach (self::DOCUMENTS as $name) {
                DB::table($name)->where('tenant_id', $tenantId)->update(['warehouse_id' => $warehouseId]);
            }

            // Dengan satu gudang, saldo gudang sesudah mutasi = saldo total.
            DB::table('stock_movements')->where('tenant_id', $tenantId)
                ->update(['warehouse_balance_after' => DB::raw('balance_after')]);
        }
    }

    private function addPermissions(): void
    {
        $permissions = [
            'warehouses.view' => ['Melihat daftar gudang & stok per gudang', 'Gudang'],
            'warehouses.manage' => ['Menambah & mengubah gudang', 'Gudang'],
            'transfers.view' => ['Melihat pindah stok antar gudang', 'Pindah Stok'],
            'transfers.create' => ['Membuat & mengubah draf pindah stok', 'Pindah Stok'],
            'transfers.post' => ['Memproses pindah stok (stok berpindah gudang)', 'Pindah Stok'],
        ];
        $now = now();

        foreach ($permissions as $slug => [$name, $group]) {
            DB::table('permissions')->updateOrInsert(
                ['slug' => $slug],
                ['name' => $name, 'group' => $group, 'updated_at' => $now, 'created_at' => $now],
            );
        }

        $ids = DB::table('permissions')->whereIn('slug', array_keys($permissions))->pluck('id', 'slug');
        $staffSlugs = ['warehouses.view', 'transfers.view', 'transfers.create', 'transfers.post'];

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
            'warehouses.view', 'warehouses.manage', 'transfers.view', 'transfers.create', 'transfers.post',
        ])->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();

        Schema::dropIfExists('stock_transfer_items');
        Schema::dropIfExists('stock_transfers');

        Schema::table('channel_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stock_warehouse_id');
        });

        foreach (array_reverse(self::DOCUMENTS) as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                if ($name === 'stock_movements') {
                    $table->dropIndex(['warehouse_id', 'product_id']);
                    $table->dropColumn('warehouse_balance_after');
                }

                $table->dropConstrainedForeignId('warehouse_id');
            });
        }

        Schema::dropIfExists('warehouse_stocks');
        Schema::dropIfExists('warehouses');
    }
};
