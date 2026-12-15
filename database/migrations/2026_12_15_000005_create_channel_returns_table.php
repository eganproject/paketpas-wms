<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Retur marketplace (dibaca dari API) dan tautannya ke dokumen retur gudang.
 * Data pembeli tidak disimpan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('channel_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('channel_account_id')->constrained()->cascadeOnDelete();
            $table->string('external_return_id', 64);
            $table->string('external_order_id', 64)->nullable();
            $table->string('status', 40)->nullable();       // status asli marketplace
            $table->string('reason', 30)->nullable();       // kunci alasan Paketpas
            $table->boolean('needs_goods_back')->default(false);
            $table->boolean('is_final')->default(false);
            $table->string('tracking_number', 100)->nullable(); // resi paket retur
            $table->decimal('refund_amount', 15, 2)->nullable();
            $table->json('items')->nullable();
            // Tautan ke dokumen retur gudang.
            $table->foreignId('return_receipt_id')->nullable()->constrained()->nullOnDelete();
            $table->string('link_status', 20)->nullable(); // waiting | needs_mapping | linked | not_needed | dismissed
            $table->string('link_note', 255)->nullable();
            $table->timestamp('linked_at')->nullable();
            $table->timestamp('external_created_at')->nullable();
            $table->timestamp('external_updated_at')->nullable();
            $table->timestamps();

            $table->unique(['channel_account_id', 'external_return_id'], 'channel_returns_external_unique');
            $table->index(['tenant_id', 'link_status']);
            $table->index(['tenant_id', 'tracking_number']);
            $table->index(['tenant_id', 'external_order_id']);
        });

        Schema::table('channel_accounts', function (Blueprint $table) {
            $table->timestamp('returns_synced_until')->nullable()->after('orders_synced_until');
        });
    }

    public function down(): void
    {
        Schema::table('channel_accounts', function (Blueprint $table) {
            $table->dropColumn('returns_synced_until');
        });

        Schema::dropIfExists('channel_returns');
    }
};
