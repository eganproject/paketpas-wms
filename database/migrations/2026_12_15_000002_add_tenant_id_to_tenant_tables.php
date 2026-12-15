<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-tenant: setiap tabel milik klien mendapat kolom tenant_id.
 *
 * Langkahnya per tabel: tambah kolom (boleh kosong) -> isi semua baris lama
 * dengan tenant #1 -> jadikan wajib. Kunci unik yang dulunya global (SKU,
 * barcode, resi/AWB, nomor dokumen, dst.) diganti menjadi unik per tenant,
 * supaya dua klien boleh memakai SKU atau resi yang sama.
 *
 * down() mengembalikan semuanya, tetapi hanya bisa berhasil selama belum ada
 * SKU/resi/nomor yang sama di dua tenant (kunci unik global akan menolak).
 */
return new class extends Migration
{
    /** Semua tabel yang isinya milik satu klien. */
    public const TABLES = [
        'users', 'roles', 'app_settings',
        'products', 'product_groups', 'product_bundle_items', 'product_imports', 'product_po_periods',
        'suppliers', 'supplier_replacements', 'supplier_replacement_items',
        'inbounds', 'inbound_items',
        'outbounds', 'outbound_items', 'outbound_bundles',
        'stock_movements', 'stock_adjustments', 'stock_adjustment_items',
        'stock_opnames', 'stock_opname_items',
        'damaged_disposals', 'damaged_disposal_items',
        'return_receipts', 'return_receipt_items', 'return_receipt_foreign_items',
        'shipment_imports', 'shipment_import_failures', 'shipment_orders', 'shipment_order_items',
        'stock_api_sync_records', 'stock_api_allowed_ips',
        'job_positions', 'work_shifts', 'holidays', 'employees',
        'attendance_locations', 'attendance_devices', 'attendance_punches', 'attendance_leaves',
    ];

    /** Kunci unik global yang menjadi unik per tenant: tabel => kolom. */
    public const UNIQUES = [
        'products' => ['sku', 'barcode'],
        'shipment_orders' => ['tracking_number'],
        'inbounds' => ['code'],
        'outbounds' => ['code'],
        'return_receipts' => ['code'],
        'stock_adjustments' => ['code'],
        'stock_opnames' => ['code'],
        'damaged_disposals' => ['code'],
        'suppliers' => ['code'],
        'employees' => ['code', 'machine_pin'],
        'roles' => ['slug'],
        'job_positions' => ['name'],
        'holidays' => ['date'],
        'stock_api_sync_records' => ['sku'],
        'stock_api_allowed_ips' => ['ip_address'],
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->foreignId('tenant_id')->nullable()->constrained('tenants')->restrictOnDelete();
            });

            DB::table($table)->whereNull('tenant_id')->update(['tenant_id' => 1]);

            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->unsignedBigInteger('tenant_id')->nullable(false)->change();
                $blueprint->index('tenant_id');
            });
        }

        foreach (self::UNIQUES as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($table, $columns) {
                foreach ($columns as $column) {
                    $blueprint->dropUnique("{$table}_{$column}_unique");
                    $blueprint->unique(['tenant_id', $column]);
                }
            });
        }

        // Pengaturan aplikasi: kunci "orders.normal_ship_days" dst. per tenant.
        Schema::table('app_settings', function (Blueprint $blueprint) {
            $blueprint->dropPrimary();
        });
        Schema::table('app_settings', function (Blueprint $blueprint) {
            $blueprint->primary(['tenant_id', 'key']);
        });
    }

    public function down(): void
    {
        // Menghapus tenant_id saat sudah ada lebih dari satu klien akan
        // mencampur data semua klien. Tolak; pindahkan/hapus klien lain dulu.
        if (Schema::hasTable('tenants') && DB::table('tenants')->where('id', '<>', 1)->exists()) {
            throw new RuntimeException('Rollback multi-tenant ditolak: masih ada klien selain tenant 1. Data klien akan tercampur.');
        }

        Schema::table('app_settings', function (Blueprint $blueprint) {
            $blueprint->dropPrimary();
        });
        Schema::table('app_settings', function (Blueprint $blueprint) {
            $blueprint->primary('key');
        });

        foreach (self::UNIQUES as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($table, $columns) {
                foreach ($columns as $column) {
                    $blueprint->dropUnique("{$table}_tenant_id_{$column}_unique");
                    $blueprint->unique($column);
                }
            });
        }

        foreach (array_reverse(self::TABLES) as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->dropForeign(['tenant_id']);
                $blueprint->dropIndex(['tenant_id']);
                $blueprint->dropColumn('tenant_id');
            });
        }
    }
};
