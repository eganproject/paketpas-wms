<?php

namespace App\Console\Commands;

use App\Tenancy\TenantTables;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ResetData extends Command
{
    protected $signature = 'reset:data
        {--force : Jalankan tanpa konfirmasi (wajib di production)}
        {--keep=* : Tabel tambahan yang tidak ikut dikosongkan}
        {--dry-run : Hanya tampilkan tabel yang akan dikosongkan}
        {--tenant= : Hanya hapus data milik tenant (klien) ini; wajib bila ada lebih dari satu tenant}';

    protected $description = 'Mengosongkan semua data, kecuali akun pengguna beserta role/hak akses dan pengaturan sistem';

    /**
     * Tabel yang selalu dipertahankan: akun & hak akses, sesi login,
     * catatan migrasi, dan pengaturan sistem.
     */
    public const KEEP = [
        'migrations',
        'tenants',
        'users',
        'roles',
        'permissions',
        'permission_role',
        'sessions',
        'mobile_tokens',
        'app_settings',
        'stock_api_allowed_ips',
        'mobile_app_releases',
        // Langganan & tagihan: riwayat invoice dan status tangguh tidak
        // boleh hilang saat data operasional dikosongkan.
        'plans',
        'billing_sequences',
        'subscriptions',
        'subscription_events',
        'invoices',
        'invoice_items',
        'payments',
        // Riwayat tindakan admin platform (profil, kontrak, modul klien).
        'platform_audit_logs',
        // Toko marketplace yang sudah dihubungkan (token-nya). Listing,
        // pesanan, dan riwayat sinkron ikut dikosongkan lalu ditarik ulang.
        'channel_accounts',
        // Daftar gudang adalah pengaturan, bukan data operasional; saldo
        // per gudang (warehouse_stocks) ikut dikosongkan bersama barang.
        'warehouses',
        // Master lokasi rak juga pengaturan; isinya (location_stocks) dikosongkan.
        'warehouse_locations',
        // Pemetaan kategori marketplace adalah pengaturan salin produk.
        'listing_category_maps',
        // Kunci app partner Shopee/TikTok milik platform, bukan data klien.
        'platform_settings',
        'platform_setting_changes',
    ];

    public function handle(): int
    {
        $tenantId = $this->option('tenant') !== null ? (int) $this->option('tenant') : null;
        $tenantCount = DB::table('tenants')->count();

        // Banyak klien di satu database: mengosongkan seluruh tabel berarti
        // menghapus data semua klien. Wajib memilih satu tenant.
        if ($tenantId === null && $tenantCount > 1) {
            $this->error("Ada {$tenantCount} tenant. Pilih satu dengan --tenant=ID; data tenant lain tidak disentuh.");

            return self::FAILURE;
        }

        if ($tenantId !== null && ! DB::table('tenants')->where('id', $tenantId)->exists()) {
            $this->error("Tenant {$tenantId} tidak ditemukan.");

            return self::FAILURE;
        }

        $keep = array_unique(array_merge(self::KEEP, (array) $this->option('keep')));
        $tables = collect($this->tables())
            ->reject(fn (string $t) => in_array($t, $keep, true))
            // Per tenant: hanya tabel milik klien yang disentuh.
            ->when($tenantId !== null, fn ($c) => $c->filter(fn (string $t) => in_array($t, TenantTables::ALL, true)))
            ->sort()
            ->values();

        $query = fn (string $t) => $tenantId === null
            ? DB::table($t)
            : DB::table($t)->where('tenant_id', $tenantId);

        if ($tables->isEmpty()) {
            $this->info('Tidak ada tabel yang perlu dikosongkan.');

            return self::SUCCESS;
        }

        $this->line('Tabel yang dipertahankan: '.implode(', ', $keep));
        $this->newLine();
        $this->table(['Tabel yang akan dikosongkan', 'Jumlah baris'], $tables->map(
            fn (string $t) => [$t, number_format($query($t)->count(), 0, ',', '.')]
        )->all());

        if ($this->option('dry-run')) {
            $this->info('Mode uji coba: tidak ada data yang dihapus.');

            return self::SUCCESS;
        }

        if (! $this->option('force')) {
            if (app()->isProduction()) {
                $this->error('Aplikasi berjalan di production. Tambahkan --force bila benar-benar ingin mengosongkan data.');

                return self::FAILURE;
            }

            if (! $this->confirm('Semua data di tabel di atas akan DIHAPUS PERMANEN. Lanjutkan?')) {
                $this->warn('Dibatalkan.');

                return self::FAILURE;
            }
        }

        Schema::disableForeignKeyConstraints();
        try {
            foreach ($tables as $table) {
                $tenantId === null ? DB::table($table)->truncate() : $query($table)->delete();
                $this->line("  dikosongkan: {$table}");
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        $this->callSilently('cache:clear');

        $this->newLine();
        $this->info("Selesai. {$tables->count()} tabel dikosongkan, akun pengguna tetap ada.");

        return self::SUCCESS;
    }

    /**
     * Nama tabel di database aktif (tanpa awalan skema).
     *
     * @return array<int, string>
     */
    private function tables(): array
    {
        $connection = DB::connection();
        $schema = match ($connection->getDriverName()) {
            'mysql', 'mariadb' => $connection->getDatabaseName(),
            'pgsql' => $connection->selectOne('select current_schema() as s')->s,
            'sqlite' => 'main',
            default => null,
        };

        return collect(Schema::getTables())
            ->filter(fn (array $t) => $schema === null || ($t['schema'] ?? $schema) === $schema)
            ->pluck('name')
            ->reject(fn (string $t) => str_starts_with($t, 'sqlite_'))
            ->all();
    }
}
