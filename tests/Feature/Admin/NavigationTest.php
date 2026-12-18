<?php

namespace Tests\Feature\Admin;

use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Struktur navigasi: menu samping dikelompokkan menurut pekerjaan, dan halaman
 * yang berkaitan digabung di bawah satu menu lalu dibuka lewat tab.
 */
class NavigationTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
        // Admin platform supaya tab Aplikasi Android dan Klien ikut terlihat.
        $this->admin->forceFill(['is_platform_admin' => true])->save();
    }

    /* --------------------------------------------------- menu samping ---- */

    public function test_the_sidebar_groups_pages_by_the_work_they_serve(): void
    {
        $sections = collect($this->sectionsFor($this->admin));

        // Kelompok menu mengikuti pekerjaan.
        $this->assertSame(['Penjualan', 'Transaksi Stok', 'Master Data', 'Produksi & Pembelian', 'Keuangan', 'Absensi', 'Laporan', 'Pengaturan', 'Admin Platform'],
            $sections->pluck('label')->filter()->values()->all());

        // Menu samping dibuat pendek: halaman berkaitan menjadi tab.
        $menu = $sections->flatMap(fn (array $section) => collect($section['items'])->pluck('label'))->all();
        foreach (['Beranda', 'Persetujuan', 'Pesanan', 'Stasiun Gudang', 'Barang Masuk', 'Retur',
            'Koreksi Stok', 'Barang', 'Pemasok', 'Kehadiran', 'Karyawan',
            'Laporan Stok', 'Laporan Penjualan', 'Pengguna & Akses', 'Akses API Stok', 'Langganan',
            'Klien', 'Tagihan Klien', 'Paket Langganan', 'Aplikasi Android'] as $entry) {
            $this->assertContains($entry, $menu);
        }

        // Halaman yang sudah menjadi tab tidak punya menu sendiri, dan Pre Order
        // serta Import Resi sudah tidak ada sama sekali.
        foreach (['Packing List', 'Import Resi', 'QC Kemas', 'Serah Terima Paket', 'Lama PO', 'Pre Order', 'Stok Opname',
            'Stok Karantina', 'Mutasi Stok', 'Kebutuhan Restock', 'Resi per Ekspedisi', 'Hak Akses',
            'Jam Kerja', 'Rekap', 'Penjualan Manual'] as $entry) {
            $this->assertNotContains($entry, $menu);
        }

        $everything = json_encode($sections->all());
        $this->assertStringNotContainsString('Import Resi', $everything);
        $this->assertStringNotContainsString('Pre Order', $everything);
    }

    public function test_manual_sales_sit_under_orders(): void
    {
        $orders = $this->item($this->sectionsFor($this->admin), 'Pesanan');

        $this->assertSame(['Daftar Pesanan', 'Dari Toko', 'Packing List', 'Penjualan Manual'],
            collect($orders['tabs'])->pluck('label')->all());
        $this->assertSame(route('admin.outbounds.index'), collect($orders['tabs'])->firstWhere('label', 'Penjualan Manual')['href']);
    }

    public function test_platform_pages_have_their_own_group_hidden_from_client_admins(): void
    {
        $platform = collect($this->sectionsFor($this->admin))->firstWhere('key', 'platform');
        $settings = collect($this->sectionsFor($this->admin))->firstWhere('key', 'settings');

        $this->assertSame(['Ringkasan Pemilik', 'Klien', 'Tagihan Klien', 'Paket Langganan', 'Kunci Marketplace', 'Aplikasi Android'],
            collect($platform['items'])->pluck('label')->all());
        // Pengaturan klien tidak lagi bercampur dengan halaman platform.
        $this->assertNotContains('Klien', collect($settings['items'])->pluck('label')->all());

        $clientAdmin = User::factory()->create(['role_id' => $this->admin->role_id, 'is_platform_admin' => false]);
        $this->assertNull(collect($this->sectionsFor($clientAdmin))->firstWhere('key', 'platform'));
    }

    public function test_profit_per_order_sits_with_the_sales_reports(): void
    {
        $sections = $this->sectionsFor($this->admin);

        $this->assertContains('Laba per Pesanan', collect($this->item($sections, 'Laporan Penjualan')['tabs'])->pluck('label')->all());
        $this->assertNotContains('Laba per Pesanan', collect($this->item($sections, 'Toko Marketplace')['tabs'])->pluck('label')->all());
    }

    public function test_users_without_the_dashboard_land_on_their_first_page_instead_of_an_error(): void
    {
        $role = Role::create(['name' => 'Mutasi Saja', 'slug' => 'mutasi-saja']);
        $role->permissions()->sync(Permission::whereIn('slug', ['movements.view'])->pluck('id'));
        $user = User::factory()->create(['role_id' => $role->id]);

        $this->actingAs($user)->get(route('admin.dashboard'))->assertRedirect(route('admin.movements.index'));

        $this->assertNull($this->item($this->sectionsFor($user), 'Beranda'));

        // Tanpa satu halaman pun, tetap ditolak.
        $nothing = Role::create(['name' => 'Kosong', 'slug' => 'kosong']);
        $this->actingAs(User::factory()->create(['role_id' => $nothing->id]))
            ->get(route('admin.dashboard'))->assertForbidden();
    }

    public function test_the_sidebar_hides_pages_the_user_may_not_open(): void
    {
        $role = Role::create(['name' => 'Mutasi Saja', 'slug' => 'mutasi-saja']);
        $role->permissions()->sync(Permission::whereIn('slug', ['dashboard.view', 'movements.view'])->pluck('id'));

        $sections = collect($this->sectionsFor(User::factory()->create(['role_id' => $role->id])));
        $json = json_encode($sections->all());

        $this->assertStringContainsString(json_encode(route('admin.movements.index')), $json);
        $this->assertStringNotContainsString(json_encode(route('admin.products.index')), $json);

        // Kelompok yang seluruh isinya tertutup tidak ditampilkan sama sekali.
        $this->assertNull($sections->firstWhere('key', 'settings'));
        $this->assertNull($sections->firstWhere('key', 'marketplace'));
    }

    /* --------------------------------------------------- tab ------------- */

    public function test_related_pages_open_as_tabs_under_one_menu(): void
    {
        $stock = $this->item($this->sectionsFor($this->admin), 'Laporan Stok');

        $this->assertSame(['admin.reports.stock', 'admin.movements.index', 'admin.reports.inventory-valuation', 'admin.reports.restock', 'admin.reports.forecast'],
            collect($stock['tabs'])->pluck('route')->all());
        // Menu samping menunjuk ke tab pertama.
        $this->assertSame(route('admin.reports.stock'), $stock['href']);
    }

    public function test_tabs_the_user_may_not_open_are_hidden(): void
    {
        $role = Role::create(['name' => 'Laporan', 'slug' => 'laporan']);
        $role->permissions()->sync(Permission::whereIn('slug', ['dashboard.view', 'movements.view', 'reports.view'])->pluck('id'));
        $user = User::factory()->create(['role_id' => $role->id]);

        $this->assertContains('admin.reports.stock', collect($this->item($this->sectionsFor($user), 'Laporan Stok')['tabs'])->pluck('route')->all());

        $role->permissions()->sync(Permission::whereIn('slug', ['dashboard.view', 'movements.view'])->pluck('id'));
        $stock = $this->item($this->sectionsFor($user->fresh()), 'Laporan Stok');
        $this->assertSame(['admin.movements.index'], collect($stock['tabs'])->pluck('route')->all());
        $this->assertSame(route('admin.movements.index'), $stock['href']);
    }

    public function test_every_tab_page_opens(): void
    {
        foreach (['orders.index', 'orders.packing', 'channels.orders.index', 'outbounds.index',
            'outbounds.marketplace', 'outbounds.handover', 'returns.marketplace', 'returns.index',
            'opnames.index', 'adjustments.index', 'disposals.index', 'attendance.index', 'attendance-leaves.index',
            'attendance.report', 'employees.index', 'work-shifts.index', 'attendance-settings.index',
            'reports.stock', 'movements.index', 'reports.restock', 'reports.owner', 'imports.daily', 'imports.couriers',
            'users.index', 'roles.index', 'channels.returns.index'] as $route) {
            $this->actingAs($this->admin)->get(route('admin.'.$route))->assertOk();
        }
    }

    public function test_the_three_return_pages_share_one_menu(): void
    {
        $sections = $this->sectionsFor($this->admin);

        $this->assertSame(['Stasiun Retur', 'Dokumen Retur', 'Retur dari Toko', 'Klaim'],
            collect($this->item($sections, 'Retur')['tabs'])->pluck('label')->all());

        // Halaman Hak Akses tersendiri sudah tidak ada; hak akses diatur di Peran.
        $this->assertNull($this->item($sections, 'Hak Akses'));
        $this->assertNull($this->item($sections, 'Retur Toko'));
    }

    public function test_the_command_palette_still_finds_pages_inside_tabs(): void
    {
        $this->actingAs($this->admin);
        request()->attributes->remove('navigation.sections');
        $labels = \App\Support\Navigation::searchIndex()->pluck('label')->all();

        foreach (['Mutasi Stok', 'Rekap Absensi', 'Buat Penerimaan Retur Baru'] as $label) {
            $this->assertContains($label, $labels);
        }
    }

    public function test_the_command_palette_lists_only_permitted_pages(): void
    {
        $role = Role::create(['name' => 'Barang Saja', 'slug' => 'barang-saja']);
        $role->permissions()->sync(Permission::whereIn('slug', ['dashboard.view', 'products.view', 'products.create'])->pluck('id'));

        $this->actingAs(User::factory()->create(['role_id' => $role->id]));
        request()->attributes->remove('navigation.sections');
        $labels = \App\Support\Navigation::searchIndex()->pluck('label')->all();

        $this->assertContains('Buat Barang Baru', $labels);
        $this->assertNotContains('Buat Pengguna Baru', $labels);
    }

    public function test_the_ready_queue_tab_carries_its_backlog_count(): void
    {
        $product = Product::create(['sku' => 'FLT-1', 'name' => 'Filter', 'unit' => 'pcs', 'min_stock' => 0]);

        $outbound = \App\Models\Outbound::create([
            'code' => \App\Models\Outbound::nextCode(), 'date' => now(),
            'type' => \App\Models\Outbound::TYPE_MARKETPLACE, 'recipient' => 'Pembeli',
            'tracking_number' => 'SPXID111', 'status' => \App\Models\Outbound::STATUS_DRAFT,
            'resi_verified_at' => now(),
        ]);
        $outbound->items()->create(['product_id' => $product->id, 'quantity' => 2, 'scanned_quantity' => 2]);

        // Tab Serah Terima Paket membawa jumlah antrean, dan menu Stasiun
        // Gudang di samping ikut menampilkannya.
        $station = $this->item($this->sectionsFor($this->admin), 'Stasiun Gudang');
        $this->assertSame(1, collect($station['tabs'])->firstWhere('label', 'Serah Terima Paket')['badge']);
        $this->assertSame(1, $station['badge']);
    }

    /* --------------------------------------------------- helpers --------- */

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function sectionsFor(User $user): array
    {
        $this->actingAs($user);
        request()->attributes->remove('navigation.sections');

        return \App\Support\Navigation::sections();
    }

    /**
     * @param  array<int, array<string, mixed>>  $sections
     * @return array<string, mixed>|null
     */
    protected function item(array $sections, string $label): ?array
    {
        return collect($sections)->flatMap(fn (array $section) => $section['items'])->firstWhere('label', $label);
    }
}
