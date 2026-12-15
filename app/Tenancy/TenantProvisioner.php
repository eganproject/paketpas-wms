<?php

namespace App\Tenancy;

use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Membuka klien baru: tenant, tiga role bawaan, dan admin pertamanya
 * (Super Admin di tenant itu, bukan admin platform). Semua dalam satu
 * transaksi, jadi gagal di tengah jalan tidak meninggalkan tenant setengah jadi.
 */
class TenantProvisioner
{
    /**
     * @return array{tenant: Tenant, admin: User}
     */
    public function create(string $name, string $slug, string $adminName, string $adminEmail, string $password): array
    {
        return DB::transaction(function () use ($name, $slug, $adminName, $adminEmail, $password) {
            $tenant = Tenant::create([
                'name' => $name,
                'slug' => Str::slug($slug),
                'is_active' => true,
            ]);

            $admin = TenantContext::current()->run($tenant->id, function () use ($adminName, $adminEmail, $password) {
                $seeder = app(RolePermissionSeeder::class);
                $seeder->syncPermissions();
                $superAdmin = $seeder->syncDefaultRoles();

                return User::create([
                    'name' => $adminName,
                    'email' => Str::lower($adminEmail),
                    'password' => Hash::make($password),
                    'role_id' => $superAdmin->id,
                    'is_active' => true,
                ]);
            });

            return ['tenant' => $tenant, 'admin' => $admin];
        });
    }

    /**
     * Token API stok baru untuk tenant; yang lama langsung tidak berlaku.
     * Hanya hash yang disimpan, jadi token polos hanya bisa dilihat sekali.
     */
    public function rotateStockApiToken(Tenant $tenant): string
    {
        $plain = 'pps_'.Str::random(48);
        $tenant->forceFill(['stock_api_token_hash' => hash('sha256', $plain)])->save();

        return $plain;
    }
}
