<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lapisan channel bersama: satu bentuk data untuk semua marketplace
 * (Shopee, TikTok Shop, dan yang menyusul). Driver per marketplace
 * (tahap 3) hanya menerjemahkan API-nya ke tabel-tabel ini.
 *
 * Semua tabel milik tenant (kolom tenant_id), sama seperti tabel klien lain.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Toko marketplace yang dihubungkan klien. Token akses toko disimpan
        // terenkripsi (APP_KEY) di kolom credentials dan tidak pernah tampil.
        Schema::create('channel_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('channel', 30);              // shopee | tiktok_shop | ...
            $table->string('environment', 10)->default('live'); // live | sandbox
            $table->string('external_shop_id', 64);
            $table->string('name');
            $table->string('region', 8)->nullable();
            $table->string('status', 20)->default('connected'); // connected | expired | disconnected
            $table->text('credentials')->nullable();    // terenkripsi, lihat ChannelAccount
            $table->timestamp('access_token_expires_at')->nullable();
            $table->timestamp('refresh_token_expires_at')->nullable();
            $table->json('settings')->nullable();       // pengaturan non-rahasia
            $table->boolean('is_active')->default(true);
            $table->boolean('order_sync_enabled')->default(true);
            // Mati sampai klien menyalakan: mengirim stok salah ke toko live mahal akibatnya.
            $table->boolean('stock_push_enabled')->default(false);
            $table->timestamp('orders_synced_until')->nullable();
            $table->timestamp('last_order_poll_at')->nullable();
            $table->timestamp('last_webhook_at')->nullable();
            $table->timestamp('last_stock_push_at')->nullable();
            $table->timestamp('last_full_stock_push_at')->nullable();
            // Rem darurat saat marketplace membatasi permintaan (429/limit).
            $table->timestamp('throttled_until')->nullable();
            $table->unsignedSmallInteger('consecutive_failures')->default(0);
            $table->string('last_error', 500)->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->timestamps();

            // Satu toko marketplace hanya milik satu klien: webhook yang masuk
            // tanpa sesi harus bisa diarahkan ke tepat satu tenant.
            $table->unique(['channel', 'environment', 'external_shop_id'], 'channel_accounts_shop_unique');
            $table->index(['tenant_id', 'channel']);
        });

        // Produk/varian di marketplace yang dipetakan ke SKU internal.
        Schema::create('channel_listings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('channel_account_id')->constrained()->cascadeOnDelete();
            $table->string('external_product_id', 64);
            $table->string('external_variant_id', 64)->default(''); // '' = produk tanpa variasi
            $table->string('external_sku', 100)->nullable();
            $table->string('title')->nullable();
            $table->string('variant_name')->nullable();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('match_type', 10)->nullable(); // auto | manual
            // Keadaan terakhir yang terbaca dari marketplace (bukan aturan harga;
            // harga per channel tahap 4 punya tabelnya sendiri).
            $table->decimal('channel_price', 15, 2)->nullable();
            $table->integer('channel_stock')->nullable();
            $table->string('channel_status', 20)->nullable();
            $table->string('image_url', 500)->nullable();
            // Hasil kirim stok terakhir.
            $table->integer('stock_pushed')->nullable();
            $table->timestamp('stock_pushed_at')->nullable();
            $table->string('stock_push_error', 255)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();

            $table->unique(['channel_account_id', 'external_product_id', 'external_variant_id'], 'channel_listings_external_unique');
            $table->index(['tenant_id', 'product_id']);
            $table->index(['channel_account_id', 'external_sku']);
        });

        // Pesanan marketplace dalam bentuk seragam.
        Schema::create('channel_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('channel_account_id')->constrained()->cascadeOnDelete();
            $table->string('external_order_id', 64);
            $table->string('status', 20);               // lihat ChannelOrder::STATUSES
            $table->string('external_status', 40)->nullable();
            $table->string('buyer_name')->nullable();
            $table->string('currency', 3)->default('IDR');
            $table->decimal('subtotal_amount', 15, 2)->nullable();
            $table->decimal('shipping_fee', 15, 2)->nullable();
            $table->decimal('total_amount', 15, 2)->nullable();
            $table->string('courier', 100)->nullable();
            $table->string('tracking_number', 100)->nullable();
            $table->timestamp('ordered_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('ship_by_at')->nullable();
            $table->timestamp('external_updated_at')->nullable(); // urutan pembaruan dari marketplace
            // Dokumen gudang yang memenuhi pesanan ini (diisi tahap 3).
            $table->foreignId('shipment_order_id')->nullable()->constrained()->nullOnDelete();
            $table->string('sync_error', 500)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['channel_account_id', 'external_order_id'], 'channel_orders_external_unique');
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'ordered_at']);
            $table->index(['tenant_id', 'tracking_number']);
        });

        Schema::create('channel_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('channel_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('channel_listing_id')->nullable()->constrained()->nullOnDelete();
            $table->string('external_item_id', 64)->nullable();
            $table->string('external_product_id', 64)->nullable();
            $table->string('external_variant_id', 64)->default('');
            $table->string('external_sku', 100)->nullable();
            $table->string('name')->nullable();
            $table->unsignedInteger('quantity');
            $table->decimal('unit_price', 15, 2)->nullable();
            $table->decimal('discount_amount', 15, 2)->nullable();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'product_id']);
        });

        // Riwayat setiap jalannya sinkron (tarik pesanan, kirim stok, webhook...).
        Schema::create('channel_sync_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('channel_account_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('operation', 30);            // orders_pull | stock_push | listings_pull | webhook
            $table->string('trigger', 12);              // webhook | schedule | manual | retry
            $table->string('status', 12);               // running | success | partial | failed | throttled | skipped
            $table->unsignedInteger('items_count')->default(0);
            $table->string('summary', 500)->nullable();
            $table->string('error', 1000)->nullable();  // sudah disensor
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->timestamps();

            $table->index(['tenant_id', 'started_at']);
            $table->index(['channel_account_id', 'operation', 'started_at']);
        });

        // Catatan kirim/tarik stok per listing.
        Schema::create('channel_stock_syncs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('channel_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('channel_listing_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('channel_sync_run_id')->nullable()->constrained()->nullOnDelete();
            $table->string('direction', 4);             // push | pull
            $table->integer('quantity');
            $table->integer('previous_quantity')->nullable();
            $table->string('status', 10);               // sent | failed | skipped
            $table->string('error', 255)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['tenant_id', 'created_at']);
            $table->index(['channel_listing_id', 'created_at']);
        });

        // Push dari marketplace. Disimpan dulu, diproses di antrean.
        Schema::create('channel_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('channel_account_id')->constrained()->cascadeOnDelete();
            $table->string('event_type', 40);
            $table->string('external_order_id', 64)->nullable();
            $table->json('payload');
            // SHA-256 isi push: kiriman ulang yang sama tidak diproses dua kali.
            $table->char('fingerprint', 64);
            $table->string('status', 12)->default('pending'); // pending | processed | ignored | failed
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('error', 500)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['channel_account_id', 'fingerprint'], 'channel_webhook_events_fingerprint_unique');
            $table->index(['tenant_id', 'status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_webhook_events');
        Schema::dropIfExists('channel_stock_syncs');
        Schema::dropIfExists('channel_sync_runs');
        Schema::dropIfExists('channel_order_items');
        Schema::dropIfExists('channel_orders');
        Schema::dropIfExists('channel_listings');
        Schema::dropIfExists('channel_accounts');
    }
};
