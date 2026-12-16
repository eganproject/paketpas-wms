<?php

namespace Tests\Feature\Channels;

use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\ChannelReturn;
use App\Models\ChannelSyncRun;
use App\Models\ChannelWebhookEvent;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Halaman admin marketplace: daftar toko, saklar, pemetaan SKU, retur toko,
 * riwayat sinkron. Setiap halaman hanya memperlihatkan dan mengubah data
 * klien yang sedang login.
 */
class ChannelAdminPagesTest extends TestCase
{
    use InteractsWithChannels;
    use RefreshDatabase;

    private User $adminA;

    private User $adminB;

    private User $staffA;

    private Tenant $tenantB;

    private ChannelAccount $shopA;

    private ChannelAccount $shopB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeChannel();
        $this->seed(RolePermissionSeeder::class);

        $this->adminA = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $this->staffA = User::factory()->create(['role_id' => Role::where('slug', 'staff-gudang')->value('id')]);
        $this->shopA = $this->account('SHOP-A', ['name' => 'Toko Alfa']);

        $this->tenantB = $this->makeTenant('klien-b');
        [$this->adminB, $this->shopB] = $this->as($this->tenantB, function () {
            $role = Role::create(['name' => 'Pemilik B', 'slug' => 'super-admin', 'is_super_admin' => true]);

            return [
                User::factory()->create(['email' => 'admin@klien-b.test', 'role_id' => $role->id]),
                $this->account('SHOP-B', ['name' => 'Toko Beta']),
            ];
        });

        app(TenantContext::class)->setFallback(null);
    }

    /** @return array<string, array{0: string}> */
    public static function pages(): array
    {
        return [
            'toko' => ['admin.channels.index'],
            'pemetaan' => ['admin.channels.listings.index'],
            'retur' => ['admin.channels.returns.index'],
            'riwayat' => ['admin.channels.logs.index'],
        ];
    }

    #[DataProvider('pages')]
    public function test_every_page_needs_the_marketplace_permission(string $route): void
    {
        $this->actingAs($this->staffA)->get(route($route))->assertForbidden();
        $this->actingAs($this->adminA)->get(route($route))->assertOk();
    }

    public function test_staff_cannot_change_a_store_or_its_mapping(): void
    {
        $listing = $this->as(1, fn () => $this->listing($this->shopA, 'P-1'));

        $this->actingAs($this->staffA)->put(route('admin.channels.update', $this->shopA), $this->toggles(stock: true, confirm: true))->assertForbidden();
        $this->actingAs($this->staffA)->put(route('admin.channels.listings.update', $listing), ['sku' => 'X'])->assertForbidden();
        $this->actingAs($this->staffA)->post(route('admin.channels.listings.auto-match'))->assertForbidden();
        $this->actingAs($this->staffA)->post(route('admin.channels.returns.retry'))->assertForbidden();
    }

    public function test_the_store_list_shows_only_the_tenants_own_stores(): void
    {
        $this->actingAs($this->adminA)->get(route('admin.channels.index'))
            ->assertOk()->assertSee('Toko Alfa')->assertDontSee('Toko Beta');

        $this->actingAs($this->adminB)->get(route('admin.channels.index'))
            ->assertOk()->assertSee('Toko Beta')->assertDontSee('Toko Alfa');
    }

    public function test_the_store_list_never_shows_tokens(): void
    {
        $this->as(1, fn () => $this->shopA->forceFill(['last_error' => 'Galat contoh tanpa rahasia'])->save());

        $this->actingAs($this->adminA)->get(route('admin.channels.index'))
            ->assertOk()
            ->assertSee('Galat contoh tanpa rahasia')
            ->assertDontSee('AT-SHOP-A-rahasia-sekali')
            ->assertDontSee('RT-SHOP-A-rahasia-sekali');
    }

    public function test_turning_on_stock_push_needs_the_single_writer_confirmation(): void
    {
        $this->actingAs($this->adminA)
            ->put(route('admin.channels.update', $this->shopA), $this->toggles(stock: true))
            ->assertSessionHasErrors('confirm_single_writer');
        $this->assertFalse($this->as(1, fn () => $this->shopA->refresh()->stock_push_enabled));

        $this->as(1, fn () => $this->shopA->forceFill(['last_full_stock_push_at' => now()])->save());

        $this->actingAs($this->adminA)
            ->put(route('admin.channels.update', $this->shopA), $this->toggles(stock: true, confirm: true))
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $shop = $this->as(1, fn () => $this->shopA->refresh());
        $this->assertTrue($shop->stock_push_enabled);
        // Kiriman pertama sesudah dinyalakan selalu rekonsiliasi penuh.
        $this->assertNull($shop->last_full_stock_push_at);

        // Mematikan tidak butuh konfirmasi.
        $this->actingAs($this->adminA)
            ->put(route('admin.channels.update', $this->shopA), $this->toggles(stock: false))
            ->assertSessionHasNoErrors();
        $this->assertFalse($this->as(1, fn () => $this->shopA->refresh()->stock_push_enabled));
    }

    public function test_stock_push_cannot_be_turned_on_for_an_expired_or_inactive_store(): void
    {
        $this->as(1, fn () => $this->shopA->forceFill(['status' => ChannelAccount::STATUS_EXPIRED])->save());

        $this->actingAs($this->adminA)
            ->put(route('admin.channels.update', $this->shopA), $this->toggles(stock: true, confirm: true))
            ->assertSessionHasErrors('stock_push_enabled');

        $this->as(1, fn () => $this->shopA->forceFill(['status' => ChannelAccount::STATUS_CONNECTED])->save());

        $this->actingAs($this->adminA)
            ->put(route('admin.channels.update', $this->shopA), $this->toggles(stock: true, confirm: true, active: false))
            ->assertSessionHasErrors('stock_push_enabled');

        $this->assertFalse($this->as(1, fn () => $this->shopA->refresh()->stock_push_enabled));
    }

    public function test_another_tenants_store_cannot_be_changed(): void
    {
        $this->actingAs($this->adminA)
            ->put(route('admin.channels.update', $this->shopB), $this->toggles(stock: true, confirm: true, active: false))
            ->assertNotFound();

        $shopB = $this->as($this->tenantB, fn () => $this->shopB->refresh());
        $this->assertTrue($shopB->is_active);
        $this->assertFalse($shopB->stock_push_enabled);
    }

    public function test_the_mapping_page_lists_only_own_listings_and_rejects_another_tenants_store_filter(): void
    {
        $this->as(1, fn () => ChannelListing::create(['channel_account_id' => $this->shopA->id, 'external_product_id' => 'P-A', 'title' => 'Kaos Alfa']));
        $this->as($this->tenantB, fn () => ChannelListing::create(['channel_account_id' => $this->shopB->id, 'external_product_id' => 'P-B', 'title' => 'Kaos Beta']));

        $this->actingAs($this->adminA)->get(route('admin.channels.listings.index'))
            ->assertOk()->assertSee('Kaos Alfa')->assertDontSee('Kaos Beta');

        $this->actingAs($this->adminA)->get(route('admin.channels.listings.index', ['account' => $this->shopB->id]))
            ->assertSessionHasErrors('account');
    }

    public function test_a_listing_is_mapped_manually_by_internal_sku_and_survives_the_next_catalog_pull(): void
    {
        [$listing, $product] = $this->as(1, function () {
            $this->product('KAOS-M');

            return [
                ChannelListing::create([
                    'channel_account_id' => $this->shopA->id, 'external_product_id' => 'P-1',
                    'external_sku' => 'kaos-m-lama', 'title' => 'Kaos M',
                ]),
                $this->product('KAOS-MERAH-M'),
            ];
        });

        $this->actingAs($this->adminA)
            ->put(route('admin.channels.listings.update', $listing), ['sku' => ' KAOS-MERAH-M '])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $listing = $this->as(1, fn () => $listing->refresh());
        $this->assertSame($product->id, $listing->product_id);
        $this->assertSame(ChannelListing::MATCH_MANUAL, $listing->match_type);

        // Tarikan katalog dan cocok otomatis tidak menimpa pasangan manual.
        $this->actingAs($this->adminA)->post(route('admin.channels.listings.auto-match'))->assertSessionHas('success');
        $this->assertSame($product->id, $this->as(1, fn () => $listing->refresh()->product_id));

        // Kembali ke otomatis: tidak ada SKU internal "kaos-m-lama", jadi lepas.
        $this->actingAs($this->adminA)->delete(route('admin.channels.listings.reset', $listing))->assertSessionHas('success');
        $listing = $this->as(1, fn () => $listing->refresh());
        $this->assertNull($listing->product_id);
        $this->assertNull($listing->match_type);
    }

    public function test_manual_mapping_only_accepts_the_tenants_own_skus_and_listings(): void
    {
        $listingA = $this->as(1, fn () => $this->listing($this->shopA, 'P-1'));
        $listingB = $this->as($this->tenantB, function () {
            $this->product('SKU-MILIK-B');

            return $this->listing($this->shopB, 'P-9');
        });

        // SKU milik klien lain tidak dikenal.
        $this->actingAs($this->adminA)
            ->put(route('admin.channels.listings.update', $listingA), ['sku' => 'SKU-MILIK-B'])
            ->assertSessionHasErrors('sku');
        $this->assertNull($this->as(1, fn () => $listingA->refresh()->product_id));

        // Listing klien lain tidak bisa disentuh.
        $this->as(1, fn () => $this->product('SKU-A'));
        $this->actingAs($this->adminA)->put(route('admin.channels.listings.update', $listingB), ['sku' => 'SKU-A'])->assertNotFound();
        $this->actingAs($this->adminA)->delete(route('admin.channels.listings.reset', $listingB))->assertNotFound();
        $this->assertNull($this->as($this->tenantB, fn () => $listingB->refresh()->product_id));
    }

    public function test_auto_match_pairs_listings_with_skus_registered_later_within_the_tenant_only(): void
    {
        $listingA = $this->as(1, fn () => ChannelListing::create([
            'channel_account_id' => $this->shopA->id, 'external_product_id' => 'P-1', 'external_sku' => 'SKU-BARU', 'title' => 'Baru',
        ]));
        $listingB = $this->as($this->tenantB, fn () => ChannelListing::create([
            'channel_account_id' => $this->shopB->id, 'external_product_id' => 'P-1', 'external_sku' => 'SKU-BARU', 'title' => 'Baru',
        ]));

        $productA = $this->as(1, fn () => $this->product('SKU-BARU'));

        $this->actingAs($this->adminA)
            ->post(route('admin.channels.listings.auto-match'), ['account' => $this->shopA->id])
            ->assertSessionHas('success');

        $listingA = $this->as(1, fn () => $listingA->refresh());
        $this->assertSame($productA->id, $listingA->product_id);
        $this->assertSame(ChannelListing::MATCH_AUTO, $listingA->match_type);
        $this->assertNull($this->as($this->tenantB, fn () => $listingB->refresh()->product_id));

        $this->actingAs($this->adminA)
            ->post(route('admin.channels.listings.auto-match'), ['account' => $this->shopB->id])
            ->assertSessionHasErrors('account');
    }

    public function test_the_missing_page_lists_active_skus_without_a_live_listing_per_store(): void
    {
        $this->as(1, function () {
            $shopC = $this->account('SHOP-C', ['name' => 'Toko Charlie']);
            $this->account('SHOP-D', ['name' => 'Toko Delta']); // katalog belum pernah ditarik

            $both = $this->product('ADA-DUA-TOKO');
            $onlyA = $this->product('ADA-DI-ALFA');
            $gone = $this->product('HILANG-DI-ALFA');
            $this->product('BELUM-DI-TOKO');
            $this->product('NONAKTIF', 0, ['is_active' => false]);

            $this->listing($this->shopA, 'P-1', $both);
            $this->listing($shopC, 'P-1', $both);
            $this->listing($this->shopA, 'P-2', $onlyA);
            $this->listing($this->shopA, 'P-3', $gone)->forceFill(['removed_at' => now()])->save();
            $this->listing($shopC, 'P-9'); // listing belum dipetakan: tetap menandai katalog sudah ditarik
        });
        $this->as($this->tenantB, fn () => $this->product('SKU-MILIK-B'));

        $page = $this->actingAs($this->adminA)->get(route('admin.channels.listings.missing'))->assertOk();
        $page->assertSee('BELUM-DI-TOKO')->assertSee('ADA-DI-ALFA')->assertSee('HILANG-DI-ALFA')->assertSee('Toko Delta')
            ->assertDontSee('ADA-DUA-TOKO')->assertDontSee('NONAKTIF')->assertDontSee('SKU-MILIK-B');

        $data = $page->viewData('products')->getCollection()->keyBy('sku');
        $this->assertSame(['Toko Charlie'], array_column($data['ADA-DI-ALFA']->missing_accounts, 'name'));
        $this->assertSame(['Toko Alfa', 'Toko Charlie'], array_column($data['BELUM-DI-TOKO']->missing_accounts, 'name'));
        $this->assertSame(3, $page->viewData('stats')['missing']);
        $this->assertSame(2, $page->viewData('checked_accounts'));

        // Disaring per toko: hanya SKU yang tidak ada di toko itu.
        $this->actingAs($this->adminA)->get(route('admin.channels.listings.missing', ['account' => $this->shopA->id]))
            ->assertOk()->assertSee('BELUM-DI-TOKO')->assertSee('HILANG-DI-ALFA')->assertDontSee('ADA-DI-ALFA');

        $this->actingAs($this->adminA)->get(route('admin.channels.listings.missing', ['account' => $this->shopB->id]))
            ->assertSessionHasErrors('account');
        $this->actingAs($this->staffA)->get(route('admin.channels.listings.missing'))->assertForbidden();
    }

    public function test_the_sync_log_shows_only_own_runs_and_failed_pushes(): void
    {
        $this->as(1, fn () => ChannelSyncRun::create([
            'channel_account_id' => $this->shopA->id, 'operation' => 'orders_pull', 'trigger' => 'schedule',
            'status' => 'failed', 'error' => 'Galat Alfa tersensor', 'started_at' => now(),
        ]));
        $this->as($this->tenantB, fn () => ChannelSyncRun::create([
            'channel_account_id' => $this->shopB->id, 'operation' => 'orders_pull', 'trigger' => 'schedule',
            'status' => 'failed', 'error' => 'Galat Beta tersensor', 'started_at' => now(),
        ]));
        $this->as(1, fn () => ChannelWebhookEvent::create([
            'channel_account_id' => $this->shopA->id, 'event_type' => 'order_status', 'external_order_id' => 'SN-1',
            'payload' => [], 'fingerprint' => 'f1', 'status' => 'failed', 'error' => 'Push Alfa gagal',
        ]));

        $this->actingAs($this->adminA)->get(route('admin.channels.logs.index', ['status' => 'problem']))
            ->assertOk()->assertSee('Galat Alfa tersensor')->assertSee('Push Alfa gagal')->assertDontSee('Galat Beta tersensor');

        $this->actingAs($this->adminB)->get(route('admin.channels.logs.index'))
            ->assertOk()->assertSee('Galat Beta tersensor')->assertDontSee('Galat Alfa tersensor')->assertDontSee('Push Alfa gagal');

        $this->actingAs($this->adminA)->get(route('admin.channels.logs.index', ['account' => $this->shopB->id]))
            ->assertSessionHasErrors('account');
    }

    public function test_the_store_returns_page_shows_only_own_returns(): void
    {
        $this->as(1, fn () => ChannelReturn::create([
            'channel_account_id' => $this->shopA->id, 'external_return_id' => 'RET-ALFA', 'status' => 'REQUESTED', 'reason' => 'damaged', 'items' => [],
        ]));
        $this->as($this->tenantB, fn () => ChannelReturn::create([
            'channel_account_id' => $this->shopB->id, 'external_return_id' => 'RET-BETA', 'status' => 'REQUESTED', 'reason' => 'damaged', 'items' => [],
        ]));

        $this->actingAs($this->adminA)->get(route('admin.channels.returns.index'))
            ->assertOk()->assertSee('RET-ALFA')->assertDontSee('RET-BETA');

        $this->actingAs($this->adminA)->get(route('admin.channels.returns.index', ['account' => $this->shopB->id]))
            ->assertSessionHasErrors('account');
    }

    public function test_the_menu_shows_the_marketplace_pages_only_to_permitted_users(): void
    {
        $this->actingAs($this->adminA)->get(route('admin.dashboard'));
        $this->actingAs($this->staffA)->get(route('admin.dashboard'))->assertDontSee(route('admin.channels.index'));
    }

    /** @return array<string, mixed> */
    private function toggles(bool $stock, bool $confirm = false, bool $active = true): array
    {
        return array_filter([
            'is_active' => $active ? '1' : '0',
            'order_sync_enabled' => '1',
            'stock_push_enabled' => $stock ? '1' : '0',
            'confirm_single_writer' => $confirm ? '1' : null,
        ], fn ($v) => $v !== null);
    }
}
