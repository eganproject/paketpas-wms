<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fitur Pre Order dan Import Resi dihapus. Pesanan kini hanya masuk dari
 * toko marketplace yang terhubung (dan Penjualan Manual).
 *
 * - product_po_periods (lama PO per produk) dibuang beserta isinya.
 * - shipment_orders.is_preorder dan po_days dibuang.
 * - Batas kirim yang dihitung dari lama PO ('po') atau dikunci lewat upload
 *   "Harus dikirim menurut TikTok" ('tiktok') dikosongkan; OrderPlanner
 *   menghitungnya ulang memakai aturan batas kirim biasa. Batas dari
 *   marketplace, berkas Shopee lama, dan yang diubah manual tidak disentuh.
 * - Riwayat berkas import (shipment_imports, shipment_import_failures) dan
 *   kolom shipment_orders.shipment_import_id dibuang. Pesanan hasil import
 *   lama tetap ada (dokumen gudang, stok, dan laporan menunjuk ke sana).
 *
 * - Hak akses imports.delete dibuang.
 *
 * down() membuat ulang tabel dan kolomnya dalam keadaan kosong; isi lamanya
 * dan hak akses yang dibuang tidak kembali (jalankan seeder bila perlu).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('shipment_orders')
            ->whereIn('ship_by_source', ['po', 'tiktok'])
            ->update(['ship_by_source' => null, 'ship_by' => null, 'ship_by_set_by' => null, 'ship_by_set_at' => null]);

        Schema::dropIfExists('product_po_periods');

        Schema::table('shipment_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('shipment_import_id');
        });

        Schema::table('shipment_orders', function (Blueprint $table) {
            $table->dropColumn(['is_preorder', 'po_days']);
        });

        Schema::dropIfExists('shipment_import_failures');
        Schema::dropIfExists('shipment_imports');

        // Hak "Menghapus data import" tidak lagi punya halaman.
        $permission = DB::table('permissions')->where('slug', 'imports.delete')->value('id');

        if ($permission) {
            DB::table('permission_role')->where('permission_id', $permission)->delete();
            DB::table('permissions')->where('id', $permission)->delete();
        }
    }

    public function down(): void
    {
        Schema::create('shipment_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->index()->constrained('tenants')->restrictOnDelete();
            $table->string('filename');
            $table->string('source')->default('ginee');
            $table->unsignedInteger('row_count')->default(0);
            $table->unsignedInteger('order_count')->default(0);
            $table->unsignedInteger('item_count')->default(0);
            $table->unsignedInteger('unmatched_sku_count')->default(0);
            $table->unsignedInteger('failed_row_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->json('detected_columns')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('shipment_import_failures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->index()->constrained('tenants')->restrictOnDelete();
            $table->foreignId('shipment_import_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('row_number');
            $table->string('order_number')->nullable();
            $table->string('tracking_number')->nullable();
            $table->string('sku')->nullable();
            $table->string('product_name')->nullable();
            $table->unsignedInteger('quantity')->nullable();
            $table->string('reason');
            $table->text('detail')->nullable();
            $table->timestamps();
        });

        Schema::table('shipment_orders', function (Blueprint $table) {
            $table->foreignId('shipment_import_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
            $table->boolean('is_preorder')->nullable()->after('order_date');
            $table->unsignedSmallInteger('po_days')->nullable()->after('computed_ship_by');
        });

        Schema::create('product_po_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->index()->constrained('tenants')->restrictOnDelete();
            $table->foreignId('product_group_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamp('starts_at');
            $table->unsignedSmallInteger('days');
            $table->string('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['product_group_id', 'starts_at']);
            $table->index(['product_id', 'starts_at']);
        });
    }
};
