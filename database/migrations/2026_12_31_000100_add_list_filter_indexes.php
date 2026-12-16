<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Indeks untuk saringan baru di halaman daftar dan pencarian cepat (Ctrl K),
 * supaya menyaring tetap cepat walau datanya terus bertambah:
 *
 *  - Rentang tanggal: retur dari toko, tagihan pemasok, perintah produksi,
 *    dan koli (selalu bersama tenant_id karena semua kueri tercakup tenant).
 *  - Lewat target produksi.
 *  - PostgreSQL: pencocokan awal nomor resi / nomor pesanan (`JX12%`) hanya
 *    bisa memakai indeks dengan text_pattern_ops bila collation basis datanya
 *    bukan "C". SQLite/MySQL sudah bisa memakai indeks biasa.
 */
return new class extends Migration
{
    /** @var array<string, array<int, array<int, string>>> */
    private array $indexes = [
        'channel_returns' => [['tenant_id', 'external_created_at']],
        'purchase_bills' => [['tenant_id', 'date']],
        'production_orders' => [['tenant_id', 'date'], ['tenant_id', 'target_date']],
        'cartons' => [['tenant_id', 'created_at']],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $table => $sets) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($table, $sets) {
                foreach ($sets as $columns) {
                    if (Schema::hasColumns($table, $columns)) {
                        $blueprint->index($columns, $this->name($table, $columns));
                    }
                }
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX IF NOT EXISTS shipment_orders_tracking_prefix_idx ON shipment_orders (tenant_id, tracking_number text_pattern_ops)');
            DB::statement('CREATE INDEX IF NOT EXISTS shipment_orders_order_number_prefix_idx ON shipment_orders (tenant_id, order_number text_pattern_ops)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS shipment_orders_tracking_prefix_idx');
            DB::statement('DROP INDEX IF EXISTS shipment_orders_order_number_prefix_idx');
        }

        foreach ($this->indexes as $table => $sets) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($table, $sets) {
                foreach ($sets as $columns) {
                    if (Schema::hasColumns($table, $columns)) {
                        $blueprint->dropIndex($this->name($table, $columns));
                    }
                }
            });
        }
    }

    /** @param  array<int, string>  $columns */
    private function name(string $table, array $columns): string
    {
        return $table.'_'.implode('_', $columns).'_filter_idx';
    }
};
