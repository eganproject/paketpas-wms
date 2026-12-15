<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admin platform: pengelola Paketpas sendiri, terpisah dari Super Admin
 * tiap tenant. Hanya admin platform yang boleh mengelola tenant dan rilis
 * APK (keduanya berlaku untuk semua klien).
 *
 * Tidak ada pengguna yang otomatis menjadi admin platform; diberikan lewat
 * `php artisan platform:admin email@contoh`.
 *
 * Izin mobile-app.* dihapus dari daftar izin role karena tidak lagi diatur
 * per role; down() mengembalikan barisnya (tanpa penugasan ke role).
 */
return new class extends Migration
{
    private const MOBILE_APP_PERMISSIONS = [
        'mobile-app.view' => 'Melihat versi aplikasi Android',
        'mobile-app.update' => 'Mengunggah & mengatur versi aplikasi Android',
        'mobile-app.delete' => 'Menghapus versi aplikasi Android',
    ];

    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_platform_admin')->default(false)->after('is_active');
        });

        DB::table('permissions')->whereIn('slug', array_keys(self::MOBILE_APP_PERMISSIONS))->delete();
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_platform_admin');
        });

        foreach (self::MOBILE_APP_PERMISSIONS as $slug => $name) {
            if (! DB::table('permissions')->where('slug', $slug)->exists()) {
                DB::table('permissions')->insert([
                    'slug' => $slug, 'name' => $name, 'group' => 'Aplikasi Android',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }
};
