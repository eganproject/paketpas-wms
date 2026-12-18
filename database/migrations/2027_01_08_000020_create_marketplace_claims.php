<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Klaim Retur & Barang Hilang (modul marketplace_claims). Lihat docs/KLAIM.md.
 *
 *  - marketplace_claims             satu klaim ke marketplace atau kurir: retur
 *                                   tidak kembali, retur kembali rusak/tidak
 *                                   sesuai, paket hilang/rusak di kurir.
 *  - marketplace_claim_items        barang yang diklaim + nilai per barang.
 *  - marketplace_claim_attachments  bukti: foto, video kemas, dokumen.
 *  - marketplace_claim_events       riwayat status & catatan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketplace_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('code', 30);
            $table->string('type', 30);
            $table->string('party', 20)->default('marketplace');
            $table->string('status', 20)->default('draft');
            $table->foreignId('channel_account_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('channel_order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('channel_return_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('return_receipt_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('shipment_order_id')->nullable()->constrained()->nullOnDelete();
            $table->string('external_order_id', 64)->nullable();
            $table->string('tracking_number', 100)->nullable();
            $table->string('courier', 100)->nullable();
            $table->string('external_claim_ref', 100)->nullable();
            $table->date('incident_date')->nullable();
            $table->date('deadline_date')->nullable();
            $table->text('description')->nullable();
            $table->decimal('claimed_amount', 15, 2)->default(0);
            $table->decimal('approved_amount', 15, 2)->nullable();
            $table->decimal('received_amount', 15, 2)->nullable();
            $table->date('received_date')->nullable();
            $table->string('resolution_note', 500)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'status', 'id']);
            $table->index(['tenant_id', 'channel_order_id']);
            $table->index(['tenant_id', 'channel_return_id']);
            $table->index(['tenant_id', 'return_receipt_id']);
            $table->index(['tenant_id', 'tracking_number']);
        });

        Schema::create('marketplace_claim_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('marketplace_claim_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('description', 255)->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('unit_value', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('marketplace_claim_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('marketplace_claim_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 12);
            $table->string('path', 255);
            $table->string('original_name', 255);
            $table->string('mime', 100)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->string('note', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('marketplace_claim_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('marketplace_claim_id')->constrained()->cascadeOnDelete();
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['marketplace_claim_id', 'id']);
        });

        $this->addPermissions();
    }

    private function addPermissions(): void
    {
        $permissions = [
            'claims.view' => 'Melihat klaim retur & barang hilang beserta buktinya',
            'claims.create' => 'Membuat & mengubah klaim, mengunggah bukti',
            'claims.resolve' => 'Mencatat pengajuan, keputusan, dan dana klaim yang diterima',
        ];
        $now = now();

        foreach ($permissions as $slug => $name) {
            DB::table('permissions')->updateOrInsert(
                ['slug' => $slug],
                ['name' => $name, 'group' => 'Klaim Retur & Barang Hilang', 'updated_at' => $now, 'created_at' => $now],
            );
        }

        $ids = DB::table('permissions')->whereIn('slug', array_keys($permissions))->pluck('id', 'slug');

        foreach (DB::table('roles')->get(['id', 'slug', 'is_super_admin']) as $role) {
            $grant = match (true) {
                (bool) $role->is_super_admin, $role->slug === 'admin' => array_keys($permissions),
                // Staf gudang menyiapkan bukti klaim; keputusan & dana tetap di admin.
                $role->slug === 'staff-gudang' => ['claims.view', 'claims.create'],
                default => [],
            };

            foreach ($grant as $slug) {
                DB::table('permission_role')->updateOrInsert(['role_id' => $role->id, 'permission_id' => $ids[$slug]]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('slug', ['claims.view', 'claims.create', 'claims.resolve'])->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();

        Schema::dropIfExists('marketplace_claim_events');
        Schema::dropIfExists('marketplace_claim_attachments');
        Schema::dropIfExists('marketplace_claim_items');
        Schema::dropIfExists('marketplace_claims');
    }
};
