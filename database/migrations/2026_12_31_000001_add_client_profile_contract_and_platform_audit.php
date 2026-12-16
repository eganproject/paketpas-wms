<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dashboard pemilik SaaS:
 *  - profil & kontak klien serta kontrak sewa (minimal N bulan) di tenants;
 *  - jenis invoice: langganan atau sekali bayar (biaya implementasi);
 *  - riwayat perubahan yang dilakukan admin platform (platform_audit_logs).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('contact_name')->nullable();
            $table->string('contact_phone', 40)->nullable();
            $table->string('contact_email')->nullable();
            $table->string('business_type', 120)->nullable();
            $table->string('city', 120)->nullable();
            $table->text('address')->nullable();
            $table->text('notes')->nullable();
            // Kontrak sewa: mulai (otomatis diisi saat invoice langganan
            // pertama lunas, bisa diubah) dan lama minimal dalam bulan.
            $table->date('contract_started_on')->nullable();
            $table->unsignedSmallInteger('contract_months')->nullable();
        });

        Schema::table('invoices', function (Blueprint $table) {
            // subscription = tagihan periode langganan; one_time = sekali
            // bayar (implementasi, kustomisasi). Yang sekali bayar tidak
            // pernah menggerakkan status langganan.
            $table->string('kind', 20)->default('subscription');
        });

        Schema::create('platform_audit_logs', function (Blueprint $table) {
            $table->id();
            // Klien yang dituju (null = tindakan tingkat platform, mis. paket).
            // Sengaja bukan "tenant_id": tabel ini global, tidak dibatasi tenant.
            $table->foreignId('client_tenant_id')->nullable()->constrained('tenants')->nullOnDelete();
            // Admin platform (bisa dari tenant lain), disimpan apa adanya.
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name')->nullable();
            $table->string('action', 60);
            $table->string('description', 255);
            $table->json('changes')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['client_tenant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_audit_logs');

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('kind');
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn([
                'contact_name', 'contact_phone', 'contact_email', 'business_type', 'city',
                'address', 'notes', 'contract_started_on', 'contract_months',
            ]);
        });
    }
};
