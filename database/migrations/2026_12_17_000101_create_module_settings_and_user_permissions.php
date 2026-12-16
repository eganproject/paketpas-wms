<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kerangka Pengaturan Modul dan izin per pengguna.
 *
 * - module_setting_changes: jejak perubahan Pengaturan Modul per tenant
 *   (nilainya ada di app_settings).
 * - permission_user: pengecualian izin per pengguna di atas izin perannya.
 *   allowed=true menambah izin, allowed=false mencabutnya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('module_setting_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('module', 50);
            $table->string('key', 150);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['tenant_id', 'module', 'created_at']);
        });

        Schema::create('permission_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained()->cascadeOnDelete();
            $table->boolean('allowed');
            $table->timestamps();

            $table->unique(['user_id', 'permission_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permission_user');
        Schema::dropIfExists('module_setting_changes');
    }
};
