<?php

namespace App\Providers;

use App\Billing\ModuleAccess;
use App\Channels\ChannelRegistry;
use App\Channels\ChannelStockNotifier;
use App\Models\MobileToken;
use App\Models\Outbound;
use App\Models\OutboundItem;
use App\Models\Product;
use App\Models\ProductBundleItem;
use App\Models\User;
use App\Platform\MarketplaceCredentials;
use App\Services\StockApiSyncService;
use App\Tenancy\TenantAgnosticUserProvider;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use App\View\PageViewFinder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Satu konteks tenant per aplikasi (per request / per perintah konsol).
        $this->app->singleton(TenantContext::class);
        $this->app->singleton(ChannelRegistry::class);
        // Definisi Pengaturan Modul & Data Sensitif ditemukan sekali per proses.
        $this->app->singleton(\App\Modules\ModuleRegistry::class);
        // Kunci marketplace dibaca sekali per permintaan / per pekerjaan antrean.
        $this->app->scoped(MarketplaceCredentials::class);

        // Halaman admin dilayani Next.js; view tanpa berkas Blade jadi pengalih.
        $this->app->bind('view.finder', fn ($app) => new PageViewFinder($app['files'], $app['config']['view.paths']));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->registerTenantAgnosticUserProvider();
        $this->registerPermissionGates();
        $this->registerMobileGuard();
        \App\Hr\ApprovalFlow::registerMorphMap();

        RateLimiter::for('stock-api', fn (Request $request) => Limit::perMinute(
            config('stock_api.rate_limit_per_minute')
        )->by(hash('sha256', (string) $request->bearerToken().'|'.$request->ip())));

        // Mesin fingerprint menghubungi server tiap ~30 detik; batasi per IP
        // supaya alamat publik ini tidak bisa dibanjiri.
        RateLimiter::for('iclock', fn (Request $request) => Limit::perMinute(120)->by($request->ip()));

        // Webhook marketplace: dibatasi per IP; marketplace mengirim beruntun saat ramai.
        RateLimiter::for('channel-webhooks', fn (Request $request) => Limit::perMinute(600)->by($request->ip()));

        Product::saved(fn (Product $product) => StockApiSyncService::sync($product));
        Product::saved(function (Product $product) {
            if ($product->wasChanged(['stock', 'is_active']) || $product->wasRecentlyCreated) {
                app(ChannelStockNotifier::class)->productsChanged([$product->id]);
            }
        });
        // Saldo per gudang berubah tanpa total berubah (pindah stok): toko
        // yang sumber stoknya satu gudang perlu angka barunya.
        \App\Models\WarehouseStock::saved(function (\App\Models\WarehouseStock $row) {
            if ($row->wasChanged('stock') || $row->wasRecentlyCreated) {
                app(ChannelStockNotifier::class)->productsChanged([(int) $row->product_id]);
            }
        });
        // Isi paket berubah: jumlah paket di marketplace ikut berubah.
        ProductBundleItem::saved(fn (ProductBundleItem $item) => app(ChannelStockNotifier::class)->productsChanged([(int) $item->bundle_id]));
        ProductBundleItem::deleted(fn (ProductBundleItem $item) => app(ChannelStockNotifier::class)->productsChanged([(int) $item->bundle_id]));
        // Dokumen keluar yang belum diproses menahan stok (Penjualan Manual
        // maupun paket marketplace): toko lain perlu angka barunya juga,
        // bukan baru saat stok rak berkurang di Serah Terima.
        OutboundItem::saved(function (OutboundItem $item) {
            if ($item->wasRecentlyCreated || $item->wasChanged(['quantity', 'product_id'])) {
                app(ChannelStockNotifier::class)->productsChanged(array_values(array_filter([
                    (int) $item->product_id, (int) $item->getOriginal('product_id'),
                ])));
            }
        });
        OutboundItem::deleted(fn (OutboundItem $item) => app(ChannelStockNotifier::class)->productsChanged(array_filter([(int) $item->product_id])));
        Outbound::saved(function (Outbound $outbound) {
            if ($outbound->wasChanged('status')) {
                app(ChannelStockNotifier::class)->productsChanged($outbound->items()->pluck('product_id')->filter()->map(fn ($id) => (int) $id)->all());
            }
        });
        Outbound::deleting(fn (Outbound $outbound) => app(ChannelStockNotifier::class)->productsChanged(
            $outbound->items()->pluck('product_id')->filter()->map(fn ($id) => (int) $id)->all(),
        ));
        Product::deleting(fn (Product $product) => StockApiSyncService::markDeleted($product));
    }

    /**
     * Provider pengguna tanpa scope tenant: login dan sesi dimuat sebelum
     * tenant diketahui (tenant justru diambil dari pengguna).
     */
    protected function registerTenantAgnosticUserProvider(): void
    {
        Auth::provider('tenant-agnostic-eloquent', fn ($app, array $config) => new TenantAgnosticUserProvider(
            $app['hash'], $config['model'],
        ));
    }

    /**
     * Guard "mobile": aplikasi Android mengirim token Bearer hasil login.
     * Pengguna yang dinonaktifkan langsung tertolak walau tokennya masih ada.
     */
    protected function registerMobileGuard(): void
    {
        Auth::viaRequest('mobile-token', function (Request $request) {
            $token = MobileToken::findPlain($request->bearerToken());

            // Tenant baru diketahui dari pengguna, jadi pengguna dimuat tanpa
            // scope tenant (token unik secara global).
            $user = $token?->user()->withoutGlobalScope(TenantScope::class)->first();

            if (! $token || ! $user?->is_active || ! $user->belongsToActiveTenant()) {
                return null;
            }

            // Cukup dicatat sekali semenit, bukan pada setiap scan.
            if (! $token->last_used_at || $token->last_used_at->lt(now()->subMinute())) {
                $token->forceFill(['last_used_at' => now()])->saveQuietly();
            }

            $token->setRelation('user', $user);
            $request->attributes->set('mobile_token', $token);

            return $user;
        });
    }

    /**
     * Setiap ability berformat "modul.aksi" diperlakukan sebagai permission,
     * sehingga can() dan @can bekerja tanpa perlu mendaftarkan gate satu per satu.
     *
     * Pemeriksaan sengaja dilakukan saat gate dipanggil, bukan saat boot, agar
     * permission yang baru ditambahkan langsung berlaku.
     */
    protected function registerPermissionGates(): void
    {
        Gate::before(function (User $user, string $ability) {
            // Kemampuan tingkat platform (lintas tenant) hanya untuk admin
            // platform; Super Admin sebuah tenant pun tidak lolos di sini.
            if (self::isPlatformAbility($ability)) {
                return $user->isPlatformAdmin();
            }

            // Modul berbayar yang tidak termasuk paket klien ini (mis.
            // Absensi & Karyawan): ditolak untuk siapa pun, Super Admin juga.
            if (app(ModuleAccess::class)->deniesAbility($user->tenant_id, $ability)) {
                return false;
            }

            if ($user->isSuperAdmin()) {
                return true;
            }

            // Izin yang butuh izin lain (mis. halaman harga butuh izin
            // melihat harga jual): ditolak bila prasyaratnya tidak ada.
            foreach (\App\Access\PermissionDependencies::for($ability) as $required) {
                if (! $user->hasPermission($required)) {
                    return false;
                }
            }

            if (! str_contains($ability, '.')) {
                return null;
            }

            // null berarti "tidak berpendapat" sehingga policy lain tetap bisa
            // dipertimbangkan; tanpa gate lain hasilnya tetap ditolak.
            return $user->hasPermission($ability) ?: null;
        });

        // Gerbang HRIS berawalan 'hr-requests.' supaya ikut tertutup bila
        // modul Absensi dimatikan (ModuleAccess::deniesAbility).
        // Kotak Persetujuan HR: boleh melihat riwayat atau boleh memutus.
        Gate::define('hr-requests.inbox', fn (User $user) => $user->can('hr-requests.view') || $user->can('hr-requests.approve'));

        // Pengajuan Saya: akun yang terhubung ke data karyawan, tanpa izin
        // khusus. Atasan memutus pengajuan bawahan dari halaman yang sama.
        Gate::define('hr-requests.self-service', fn (User $user) => ModuleAccess::active(ModuleAccess::ATTENDANCE)
            && (bool) module_setting('hr.self_service')
            && $user->employee()->exists());
    }

    /**
     * Rilis APK berlaku untuk HP semua klien, dan pengelolaan tenant
     * menyentuh semua klien, jadi keduanya milik admin platform.
     */
    public static function isPlatformAbility(string $ability): bool
    {
        return str_starts_with($ability, 'platform.') || str_starts_with($ability, 'mobile-app.');
    }
}
