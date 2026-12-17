<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dua modul berbayar baru. Lihat docs/SALIN-PRODUK.md dan
 * docs/REKONSILIASI-DANA.md.
 *
 * Salin & Terbitkan Produk (listing_studio):
 *  - products: berat & ukuran paket + deskripsi (barang tanpa induk) untuk
 *    marketplace. Varian memakai deskripsi induknya (product_groups).
 *  - listing_category_maps   kategori sumber → kategori + atribut toko tujuan,
 *                            diingat per klien dan dipakai ulang.
 *  - listing_copy_batches    satu kiriman massal ke satu toko tujuan.
 *  - listing_copy_items      satu produk dalam kiriman: status & log hasil.
 *  - listing_publications    produk toko yang dibuat/diperbarui dari master
 *                            Paketpas (untuk "Perbarui dari master").
 *
 * Rekonsiliasi Dana (settlement_recon):
 *  - channel_payouts         dana yang benar-benar dicairkan marketplace per
 *                            pesanan (Shopee escrow, TikTok statement).
 *  - channel_orders.recon_*  catatan & tanda selesai diperiksa per pesanan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->text('description')->nullable();
            $table->unsignedInteger('weight_grams')->nullable();
            $table->unsignedSmallInteger('length_cm')->nullable();
            $table->unsignedSmallInteger('width_cm')->nullable();
            $table->unsignedSmallInteger('height_cm')->nullable();
        });

        Schema::create('listing_category_maps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('source_key', 191);
            $table->string('source_label', 255)->nullable();
            $table->string('target_channel', 30);
            $table->string('target_category_id', 50);
            $table->string('target_category_name', 255)->nullable();
            $table->json('attributes')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'source_key', 'target_channel']);
        });

        Schema::create('listing_copy_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('mode', 10)->default('create');
            $table->string('source_type', 10);
            $table->foreignId('source_account_id')->nullable()->constrained('channel_accounts')->nullOnDelete();
            $table->foreignId('target_account_id')->constrained('channel_accounts')->cascadeOnDelete();
            $table->json('options')->nullable();
            $table->string('status', 12)->default('queued');
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('succeeded')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'id']);
            $table->index(['tenant_id', 'target_account_id', 'id']);
        });

        Schema::create('listing_copy_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('batch_id')->constrained('listing_copy_batches')->cascadeOnDelete();
            $table->string('source_ref', 100);
            $table->string('source_label', 255)->nullable();
            $table->json('overrides')->nullable();
            $table->string('status', 12)->default('pending');
            $table->text('message')->nullable();
            $table->string('target_external_product_id', 64)->nullable();
            $table->json('result')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->index(['batch_id', 'status', 'id']);
        });

        Schema::create('listing_publications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('channel_account_id')->constrained()->cascadeOnDelete();
            $table->string('external_product_id', 64);
            $table->string('source_ref', 100);
            $table->string('title', 255)->nullable();
            $table->string('content_hash', 64)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['channel_account_id', 'external_product_id']);
            $table->index(['tenant_id', 'source_ref']);
        });

        Schema::create('channel_payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('channel_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('channel_order_id')->nullable()->constrained()->nullOnDelete();
            $table->string('external_order_id', 64);
            $table->string('reference', 64)->default('');
            $table->decimal('amount', 15, 2);
            $table->timestamp('released_at')->nullable();
            $table->timestamps();

            $table->unique(['channel_account_id', 'external_order_id', 'reference']);
            $table->index(['tenant_id', 'released_at']);
            $table->index(['tenant_id', 'channel_order_id']);
        });

        Schema::table('channel_orders', function (Blueprint $table) {
            $table->decimal('payout_amount', 15, 2)->nullable();
            $table->timestamp('payout_released_at')->nullable();
            $table->string('recon_note', 255)->nullable();
            $table->timestamp('recon_resolved_at')->nullable();
            $table->foreignId('recon_resolved_by')->nullable()->constrained('users')->nullOnDelete();

            $table->index(['tenant_id', 'status', 'payout_released_at']);
        });

        $this->addPermissions();
    }

    private function addPermissions(): void
    {
        $permissions = [
            'listing-studio.view' => ['Melihat salin produk marketplace dan lognya', 'Salin & Terbitkan Produk'],
            'listing-studio.publish' => ['Menerbitkan & menyalin produk ke toko, atur pemetaan kategori', 'Salin & Terbitkan Produk'],
            'settlements.view' => ['Melihat rekonsiliasi dana pencairan marketplace', 'Rekonsiliasi Dana'],
            'settlements.update' => ['Menandai selisih dana sudah diperiksa & menarik ulang pencairan', 'Rekonsiliasi Dana'],
        ];
        $now = now();

        foreach ($permissions as $slug => [$name, $group]) {
            DB::table('permissions')->updateOrInsert(
                ['slug' => $slug],
                ['name' => $name, 'group' => $group, 'updated_at' => $now, 'created_at' => $now],
            );
        }

        $ids = DB::table('permissions')->whereIn('slug', array_keys($permissions))->pluck('id', 'slug');

        foreach (DB::table('roles')->get(['id', 'slug', 'is_super_admin']) as $role) {
            if (! $role->is_super_admin && $role->slug !== 'admin') {
                continue;
            }

            foreach ($ids as $permissionId) {
                DB::table('permission_role')->updateOrInsert(['role_id' => $role->id, 'permission_id' => $permissionId]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('slug', [
            'listing-studio.view', 'listing-studio.publish', 'settlements.view', 'settlements.update',
        ])->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();

        Schema::table('channel_orders', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'status', 'payout_released_at']);
            $table->dropConstrainedForeignId('recon_resolved_by');
            $table->dropColumn(['payout_amount', 'payout_released_at', 'recon_note', 'recon_resolved_at']);
        });

        Schema::dropIfExists('channel_payouts');
        Schema::dropIfExists('listing_publications');
        Schema::dropIfExists('listing_copy_items');
        Schema::dropIfExists('listing_copy_batches');
        Schema::dropIfExists('listing_category_maps');

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['description', 'weight_grams', 'length_cm', 'width_cm', 'height_cm']);
        });
    }
};
