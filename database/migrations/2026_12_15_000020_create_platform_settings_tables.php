<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengaturan tingkat platform (global, bukan per klien), mis. kunci app
 * partner Shopee & TikTok Shop yang diisi admin platform dari halaman
 * Kunci Marketplace. Nilai selalu terenkripsi dengan APP_KEY.
 *
 * platform_setting_changes = jejak siapa mengubah apa, tanpa nilainya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_settings', function (Blueprint $table) {
            $table->string('key', 100)->primary();
            $table->text('value');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('platform_setting_changes', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->index();
            $table->string('action', 10);   // set | cleared
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_setting_changes');
        Schema::dropIfExists('platform_settings');
    }
};
