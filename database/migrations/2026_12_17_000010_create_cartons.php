<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sistem kolian.
 *
 *  - products.units_per_carton: isi satu koli dalam satuan dasar (pcs).
 *    Kosong berarti barangnya tidak diterima per koli.
 *  - inbound_items: jumlah koli, isi per koli (dicatat saat dokumen dibuat,
 *    supaya perubahan master barang tidak mengubah dokumen lama), dan pcs
 *    lepas. quantity tetap total pcs dan tetap jadi dasar stok.
 *  - cartons: satu baris per koli fisik, dibuat saat penerimaan disetujui.
 *    Kodenya dicetak sebagai QR dan ditempel di kolinya.
 *  - carton_events: riwayat perjalanan koli (diterima, dibuka, dan nanti
 *    dipindah gudang).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedInteger('units_per_carton')->nullable()->after('unit');
        });

        Schema::table('inbound_items', function (Blueprint $table) {
            $table->unsignedInteger('carton_quantity')->default(0)->after('quantity');
            $table->unsignedInteger('units_per_carton')->nullable()->after('carton_quantity');
            $table->unsignedInteger('loose_quantity')->default(0)->after('units_per_carton');
        });

        Schema::create('cartons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('code', 30);
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->foreignId('inbound_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('inbound_item_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('sequence')->default(1);
            $table->unsignedInteger('sequence_total')->default(1);
            $table->string('status', 20)->default('sealed');
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('labels_printed_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'product_id', 'status']);
            $table->index('inbound_id');
        });

        Schema::create('carton_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('carton_id')->constrained()->cascadeOnDelete();
            $table->string('type', 30);
            $table->nullableMorphs('reference');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('note')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['carton_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('carton_events');
        Schema::dropIfExists('cartons');

        Schema::table('inbound_items', function (Blueprint $table) {
            $table->dropColumn(['carton_quantity', 'units_per_carton', 'loose_quantity']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('units_per_carton');
        });
    }
};
