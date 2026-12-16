<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Otomatisasi opsional (lihat docs/OTOMATISASI.md).
 *
 *  - purchase_orders.origin / production_orders.origin: penanda draf yang
 *    dibuat mesin (auto_restock, auto_plan), supaya draf berikutnya
 *    menyambung ke draf yang sama dan pengguna tahu asalnya.
 *  - shipment_orders.sla_alerted_for: batas kirim yang sudah diingatkan;
 *    bila batas kirim resi berubah, resi itu diingatkan lagi.
 *  - izin imports.sla_alerts: penerima email pengingat batas kirim
 *    ("kepala gudang"). Diberikan ke Super Admin dan Admin yang ada.
 */
return new class extends Migration
{
    private const PERMISSION = 'imports.sla_alerts';

    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->string('origin', 20)->nullable();
            $table->index(['tenant_id', 'origin', 'status']);
        });

        Schema::table('production_orders', function (Blueprint $table) {
            $table->string('origin', 20)->nullable();
            $table->index(['tenant_id', 'origin', 'status']);
        });

        Schema::table('shipment_orders', function (Blueprint $table) {
            // Batas kirim yang sudah diingatkan. Bila batasnya berubah (diubah
            // tangan atau dihitung ulang), resi itu diingatkan lagi.
            $table->timestamp('sla_alerted_for')->nullable();
        });

        $now = now();
        DB::table('permissions')->updateOrInsert(
            ['slug' => self::PERMISSION],
            ['name' => 'Menerima email pengingat batas kirim pesanan', 'group' => 'Pesanan Marketplace', 'created_at' => $now, 'updated_at' => $now],
        );

        $permissionId = DB::table('permissions')->where('slug', self::PERMISSION)->value('id');
        $roleIds = DB::table('roles')->where(fn ($query) => $query->where('is_super_admin', true)->orWhere('slug', 'admin'))->pluck('id');

        foreach ($roleIds as $roleId) {
            DB::table('permission_role')->updateOrInsert(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
    }

    public function down(): void
    {
        $id = DB::table('permissions')->where('slug', self::PERMISSION)->value('id');
        DB::table('permission_role')->where('permission_id', $id)->delete();
        DB::table('permission_user')->where('permission_id', $id)->delete();
        DB::table('permissions')->where('id', $id)->delete();

        Schema::table('shipment_orders', function (Blueprint $table) {
            $table->dropColumn('sla_alerted_for');
        });

        Schema::table('production_orders', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'origin', 'status']);
            $table->dropColumn('origin');
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'origin', 'status']);
            $table->dropColumn('origin');
        });
    }
};
