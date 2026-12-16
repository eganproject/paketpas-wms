<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Koli + multi gudang.
 *
 *  - cartons.warehouse_id: gudang tempat koli berada sekarang. Diisi gudang
 *    penerimaannya saat koli dibuat, dan berpindah saat koli ikut pindah stok.
 *    Koli lama diisi dari penerimaannya, atau gudang default tenant.
 *  - stock_transfer_cartons: koli yang discan pada dokumen pindah stok.
 *    Unitnya tetap tercatat di baris barang (stock_transfer_items); tabel ini
 *    hanya menandai koli mana yang ikut pindah.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cartons', function (Blueprint $table) {
            $table->foreignId('warehouse_id')->nullable()->after('product_id')->constrained()->restrictOnDelete();
            $table->index(['tenant_id', 'warehouse_id', 'status']);
        });

        foreach (DB::table('cartons')->whereNull('warehouse_id')->distinct()->pluck('tenant_id') as $tenantId) {
            $default = DB::table('warehouses')->where('tenant_id', $tenantId)->orderByDesc('is_default')->orderBy('id')->value('id');

            DB::table('cartons')->where('tenant_id', $tenantId)->whereNull('warehouse_id')->orderBy('id')
                ->each(function ($carton) use ($default) {
                    $warehouse = $carton->inbound_id
                        ? DB::table('inbounds')->where('id', $carton->inbound_id)->value('warehouse_id')
                        : null;

                    DB::table('cartons')->where('id', $carton->id)->update(['warehouse_id' => $warehouse ?: $default]);
                });
        }

        Schema::create('stock_transfer_cartons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('stock_transfer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('carton_id')->constrained()->restrictOnDelete();

            $table->unique(['stock_transfer_id', 'carton_id']);
            $table->index('carton_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_transfer_cartons');

        Schema::table('cartons', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'warehouse_id', 'status']);
            $table->dropConstrainedForeignId('warehouse_id');
        });
    }
};
