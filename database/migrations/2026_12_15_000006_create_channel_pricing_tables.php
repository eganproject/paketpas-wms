<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Harga per channel (tahap 4). Lihat docs/PRICING.md.
 *
 *  - products.base_price      harga jual dasar per SKU (per tenant, karena
 *                             products milik tenant)
 *  - channel_price_rules      aturan markup/pembulatan/margin minimum, tiga
 *                             tingkat: bawaan tenant, per channel, per toko
 *  - channel_price_overrides  harga tetap satu SKU di satu toko
 *  - channel_price_changes    riwayat perubahan harga: siapa, kapan, dari-ke
 *  - channel_price_pushes     catatan kirim harga ke toko (terkirim, ditolak
 *                             marketplace, atau ditahan karena di bawah batas)
 *
 * Kirim harga mati bawaan per toko (price_push_enabled).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('base_price', 15, 2)->nullable()->after('cost');
        });

        Schema::create('channel_price_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            // "default" | "channel:shopee" | "account:12". Satu kolom kunci supaya
            // unik juga berlaku saat channel/toko kosong (NULL tidak pernah sama).
            $table->string('scope_key', 60);
            $table->string('channel', 30)->nullable();
            $table->foreignId('channel_account_id')->nullable()->constrained()->cascadeOnDelete();
            $table->decimal('markup_percent', 7, 2)->default(0);
            $table->decimal('markup_amount', 15, 2)->default(0);
            $table->unsignedInteger('rounding_step')->default(0); // 0 = tanpa pembulatan
            $table->string('rounding_mode', 10)->default('up');   // up | nearest | down
            // Margin minimum di atas HPP. Kosong = ikut tingkat di atasnya.
            $table->decimal('min_margin_percent', 7, 2)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'scope_key']);
        });

        Schema::create('channel_price_overrides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('channel_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->decimal('price', 15, 2);
            $table->timestamps();

            $table->unique(['channel_account_id', 'product_id']);
            $table->index(['tenant_id', 'product_id']);
        });

        Schema::create('channel_price_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('channel_account_id')->nullable()->constrained()->nullOnDelete();
            $table->string('scope_key', 60)->nullable();
            $table->string('field', 30);
            $table->string('old_value', 40)->nullable();
            $table->string('new_value', 40)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['tenant_id', 'created_at']);
            $table->index(['tenant_id', 'product_id']);
        });

        Schema::create('channel_price_pushes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('channel_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('channel_listing_id')->constrained()->cascadeOnDelete();
            $table->foreignId('channel_sync_run_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('price', 15, 2);
            $table->decimal('previous_price', 15, 2)->nullable();
            $table->string('status', 10); // sent | failed | rejected
            $table->string('error', 255)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['tenant_id', 'created_at']);
            $table->index(['channel_listing_id', 'created_at']);
        });

        Schema::table('channel_listings', function (Blueprint $table) {
            $table->decimal('price_pushed', 15, 2)->nullable()->after('stock_push_error');
            $table->timestamp('price_pushed_at')->nullable()->after('price_pushed');
            $table->string('price_push_error', 255)->nullable()->after('price_pushed_at');
        });

        Schema::table('channel_accounts', function (Blueprint $table) {
            // Mati sampai klien menyalakan: harga salah di toko live langsung
            // terjual rugi.
            $table->boolean('price_push_enabled')->default(false)->after('stock_push_enabled');
            $table->timestamp('last_price_push_at')->nullable()->after('last_full_stock_push_at');
        });
    }

    public function down(): void
    {
        Schema::table('channel_accounts', function (Blueprint $table) {
            $table->dropColumn(['price_push_enabled', 'last_price_push_at']);
        });

        Schema::table('channel_listings', function (Blueprint $table) {
            $table->dropColumn(['price_pushed', 'price_pushed_at', 'price_push_error']);
        });

        Schema::dropIfExists('channel_price_pushes');
        Schema::dropIfExists('channel_price_changes');
        Schema::dropIfExists('channel_price_overrides');
        Schema::dropIfExists('channel_price_rules');

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('base_price');
        });
    }
};
