<?php

namespace Tests\Feature\Frontend;

use App\Channels\ChannelOrderIngestor;
use App\Channels\Data\ChannelOrderData;
use App\Channels\Data\ChannelOrderItemData;
use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\ChannelOrder;
use App\Models\ChannelPriceChange;
use App\Models\ChannelPriceRule;
use App\Models\ChannelReturn;
use App\Models\ChannelStockAllocation;
use App\Models\ChannelSyncRun;
use App\Models\ChannelWebhookEvent;
use App\Models\Inbound;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Channels\InteractsWithChannels;
use Tests\TestCase;

/**
 * Data yang dibaca halaman Toko Marketplace dan Persetujuan di tampilan
 * Next.js (frontend/src/app/channels, frontend/src/app/approvals).
 *
 * Selain bentuk data: token toko tidak pernah ikut JSON, dan HPP/laba
 * hanya terkirim bagi izin prices.view_cost, sama dengan halaman Blade.
 */
class ChannelsApprovalsPagesTest extends TestCase
{
    use InteractsWithChannels;
    use RefreshDatabase;

    private User $admin;

    private User $staff;

    /** Boleh melihat toko & mengubah harga, tetapi tidak boleh melihat HPP. */
    private User $viewer;

    private ChannelAccount $shop;

    private Product $kaos;

    private Tenant $tenantB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeChannel();
        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $this->staff = User::factory()->create(['role_id' => Role::where('slug', 'staff-gudang')->value('id')]);
        $role = Role::create(['name' => 'Admin Toko', 'slug' => 'admin-toko', 'is_super_admin' => false]);
        $role->permissions()->sync(Permission::whereIn('slug', [
            'channels.view', 'channels.update', 'prices.view', 'prices.update', 'products.update',
        ])->pluck('id'));
        $this->viewer = User::factory()->create(['role_id' => $role->id]);

        $this->shop = $this->account('SHOP-A', ['name' => 'Toko Alfa'], ['partner_key' => 'PK-sangat-rahasia-123']);
        $this->shop->forceFill(['settings' => ['shop_cipher' => 'CIPHER-RAHASIA'], 'last_error' => 'Batas panggilan'])->save();
        $this->kaos = $this->product('KAOS-1', 10, ['name' => 'Kaos Polos', 'cost' => 43210]);
        $this->kaos->forceFill(['base_price' => 65000])->save();

        $this->tenantB = $this->makeTenant('klien-b');
        $this->as($this->tenantB, function () {
            $shop = $this->account('SHOP-B', ['name' => 'Toko Beta']);
            ChannelSyncRun::create(['channel_account_id' => $shop->id, 'operation' => 'orders_pull', 'trigger' => 'schedule', 'status' => 'failed', 'error' => 'Galat Beta', 'started_at' => now()]);
        });

        app(TenantContext::class)->setFallback(null);
    }

    protected function next(string $uri, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->admin)->getJson($uri, ['X-Paketpas-Client' => 'next']);
    }

    /** Tidak ada token, kunci rahasia, atau pengaturan teknis toko di JSON. */
    private function assertNoSecrets(TestResponse $response): void
    {
        $raw = $response->getContent();

        foreach (['AT-SHOP-A-rahasia-sekali', 'RT-SHOP-A-rahasia-sekali', 'PK-sangat-rahasia-123', 'CIPHER-RAHASIA', '"credentials"', '"settings"', '"access_token"', '"refresh_token"'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }
    }

    /** Tulis data milik klien A (tenant fallback dimatikan di setUp). */
    private function inA(callable $callback): mixed
    {
        return $this->as(1, $callback);
    }

    private function mappedListing(): ChannelListing
    {
        return $this->inA(fn () => ChannelListing::create([
            'channel_account_id' => $this->shop->id, 'external_product_id' => 'P-1', 'external_sku' => 'KAOS-1',
            'title' => 'Kaos Polos Shopee', 'variant_name' => 'Hitam', 'product_id' => $this->kaos->id,
            'match_type' => 'manual', 'channel_price' => 70000, 'channel_stock' => 4,
        ]));
    }

    /* ------------------------------------------------------- toko -- */

    public function test_accounts_page_sends_labels_counts_and_runs_without_secrets(): void
    {
        $this->mappedListing();
        $this->inA(function () {
            ChannelListing::create(['channel_account_id' => $this->shop->id, 'external_product_id' => 'P-2', 'title' => 'Belum']);
            ChannelSyncRun::create(['channel_account_id' => $this->shop->id, 'operation' => 'stock_push', 'trigger' => 'schedule', 'status' => 'partial', 'started_at' => now()]);
        });

        $response = $this->next(route('admin.channels.index'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.channels.index')
            ->assertJsonStructure(['data' => [
                'accounts' => [['id', 'name', 'channel', 'external_shop_id', 'is_active', 'order_sync_enabled', 'stock_push_enabled',
                    'listings_count', 'mapped_count', 'pending_returns_count', 'access_token_expires_at', 'last_error',
                    'marketplace', 'environment_label', 'status_label', 'status_tone', 'is_throttled']],
                'lastRuns', 'syncEnabled',
            ]])
            ->assertJsonPath('data.accounts.0.listings_count', 2)
            ->assertJsonPath('data.accounts.0.mapped_count', 1)
            ->assertJsonPath('data.accounts.0.status_label', 'Terhubung')
            ->assertJsonPath('data.lastRuns.'.$this->shop->id.'.0.status_label', 'Sebagian')
            ->assertJsonPath('data.lastRuns.'.$this->shop->id.'.0.operation_label', 'Kirim stok');

        $this->assertNoSecrets($response);
        $this->assertStringNotContainsString('Toko Beta', $response->getContent());
    }

    public function test_marketplace_pages_need_their_permission(): void
    {
        foreach (['admin.channels.index', 'admin.channels.listings.index', 'admin.channels.returns.index', 'admin.channels.logs.index', 'admin.channels.allocations.index', 'admin.channels.profit.index', 'admin.channels.prices.index'] as $route) {
            $this->next(route($route), $this->staff)->assertForbidden();
        }

        $this->next(route('admin.approvals.index'), $this->viewer)->assertForbidden();
    }

    public function test_turning_on_stock_push_without_confirmation_is_a_field_error(): void
    {
        $this->actingAs($this->admin)
            ->putJson(route('admin.channels.update', $this->shop), ['is_active' => true, 'order_sync_enabled' => true, 'stock_push_enabled' => true], ['X-Paketpas-Client' => 'next'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('confirm_single_writer');
    }

    /* -------------------------------------------------- pemetaan -- */

    public function test_listings_page_sends_rows_stats_and_accounts(): void
    {
        $this->mappedListing();

        $response = $this->next(route('admin.channels.listings.index', ['status' => 'manual']))
            ->assertOk()
            ->assertJsonPath('view', 'admin.channels.listings')
            ->assertJsonStructure(['data' => [
                'listings' => ['data' => [['id', 'title', 'variant_name', 'external_sku', 'match_type', 'channel_stock', 'removed_at',
                    'account' => ['id', 'name'], 'product' => ['id', 'sku', 'name']]], 'meta'],
                'accounts' => [['id', 'name', 'channel', 'marketplace']],
                'stats' => ['total', 'unmapped', 'manual'],
            ]])
            ->assertJsonPath('data.listings.data.0.product.sku', 'KAOS-1')
            ->assertJsonPath('data.stats.manual', 1);

        $this->assertNoSecrets($response);
    }

    public function test_manual_mapping_with_unknown_sku_is_a_field_error(): void
    {
        $listing = $this->mappedListing();

        $this->actingAs($this->admin)
            ->putJson(route('admin.channels.listings.update', $listing), ['sku' => 'TIDAK-ADA'], ['X-Paketpas-Client' => 'next'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('sku');
    }

    /* ----------------------------------------------------- harga -- */

    public function test_price_quotes_hide_cost_and_floor_without_the_cost_permission(): void
    {
        $this->mappedListing();
        $this->inA(function () {
            ChannelPriceRule::create(['scope_key' => 'default', 'markup_percent' => 10, 'min_margin_percent' => 15]);
            ChannelPriceChange::create(['product_id' => $this->kaos->id, 'field' => 'base_price', 'old_value' => null, 'new_value' => '65000']);
        });

        $admin = $this->next(route('admin.channels.prices.index'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.channels.prices')
            ->assertJsonStructure(['data' => [
                'accounts', 'account' => ['id', 'name', 'channel', 'price_push_enabled'], 'defaultRule', 'channelRule', 'accountRule',
                'canViewCost', 'canUpdate', 'syncEnabled', 'supportsPush',
                'products' => ['data' => [['id', 'sku', 'name', 'base_price']], 'meta'],
                'quotes' => [(string) $this->kaos->id => ['status', 'price', 'source_label', 'message', 'sendable', 'pending', 'cost', 'floor']],
                'overrides', 'listingsByProduct', 'preview', 'stats' => ['products', 'send', 'held', 'unpriced'],
                'changes' => [['id', 'field', 'field_label', 'old_value', 'new_value', 'created_at']],
            ]])
            ->assertJsonPath('data.canViewCost', true)
            ->assertJsonPath('data.quotes.'.$this->kaos->id.'.source_label', 'aturan bawaan')
            ->assertJsonPath('data.defaultRule.min_margin_percent', '15.00');
        $this->assertNoSecrets($admin);

        $viewer = $this->next(route('admin.channels.prices.index'), $this->viewer)
            ->assertOk()
            ->assertJsonPath('data.canViewCost', false)
            ->assertJsonPath('data.quotes.'.$this->kaos->id.'.price', 71500);
        $quote = $viewer->json('data.quotes.'.$this->kaos->id);
        $this->assertArrayNotHasKey('cost', $quote);
        $this->assertArrayNotHasKey('floor', $quote);
        // Sama dengan Blade: batas margin terlihat oleh prices.update.
        $this->assertSame('15.00', $viewer->json('data.defaultRule.min_margin_percent'));
        $this->assertStringNotContainsString('49691', $viewer->getContent()); // batas bawah 43210 × 1,15
    }

    public function test_price_page_without_accounts_still_renders(): void
    {
        $this->inA(fn () => ChannelAccount::query()->delete());

        $this->next(route('admin.channels.prices.index'))
            ->assertOk()
            ->assertJsonPath('data.account', null)
            ->assertJsonPath('data.products', null)
            ->assertJsonPath('data.accounts', []);
    }

    /* --------------------------------------------------- alokasi -- */

    public function test_allocation_page_sends_participants_overrides_labels_and_preview(): void
    {
        $this->inA(function () {
            $this->shop->forceFill(['stock_push_enabled' => true, 'stock_allocation_mode' => 'percent', 'stock_allocation_value' => 60])->save();
            ChannelStockAllocation::create(['channel_account_id' => $this->shop->id, 'product_id' => $this->kaos->id, 'mode' => 'fixed', 'value' => 3]);
        });

        $response = $this->next(route('admin.channels.allocations.index', ['sku' => 'KAOS-1']))
            ->assertOk()
            ->assertJsonPath('view', 'admin.channels.allocations')
            ->assertJsonStructure(['data' => [
                'accounts' => [['id', 'name', 'stock_allocation_mode', 'stock_allocation_value', 'allocation_label']],
                'participants' => [['id', 'name']], 'remainder', 'remainderLabels',
                'overrides' => [['id', 'mode', 'value', 'description', 'account' => ['id', 'name'], 'product' => ['id', 'sku', 'name']]],
                'preview' => ['available', 'shares'], 'previewProduct' => ['id', 'sku'], 'canUpdate',
            ]])
            ->assertJsonPath('data.accounts.0.allocation_label', '60% stok tersedia')
            ->assertJsonPath('data.overrides.0.description', 'Tetap 3 unit')
            ->assertJsonPath('data.preview.available', 10);

        $this->assertNoSecrets($response);
    }

    public function test_blade_allocation_page_has_no_frontend_only_data(): void
    {
        $this->actingAs($this->admin)->get(route('admin.channels.allocations.index'))
            ->assertOk()->assertViewMissing('remainderLabels');
    }

    /* ------------------------------------------------------ laba -- */

    private function order(): ChannelOrder
    {
        return $this->inA(function () {
            $order = app(ChannelOrderIngestor::class)->ingest($this->shop, new ChannelOrderData(
            externalOrderId: 'PESANAN-A', status: 'completed',
            items: [new ChannelOrderItemData(1, 'P-1', '', 'KAOS-1', 'Kaos', '100000.00')],
            buyerName: 'Budi Pembeli', orderedAt: now()->subDay(), updatedAt: now(),
        ));
            $order->forceFill(['manual_other_cost' => 2500, 'manual_note' => 'Bubble wrap'])->save();

            return $order;
        });
    }

    public function test_profit_index_hides_cost_and_profit_without_the_cost_permission(): void
    {
        $order = $this->order();

        $this->next(route('admin.channels.profit.index'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.channels.profit')
            ->assertJsonStructure(['data' => [
                'orders' => ['data' => [['id', 'external_order_id', 'ordered_at', 'account' => ['id', 'name']]], 'meta'],
                'rows' => [(string) $order->id => ['revenue', 'fee', 'shipping', 'other', 'cost', 'profit', 'source', 'fee_estimated', 'missing_cost']],
                'total' => ['orders', 'revenue', 'fee', 'shipping', 'other', 'cost', 'profit', 'missing_cost', 'estimated'],
                'byAccount' => [['id', 'name', 'orders', 'revenue', 'cost', 'profit']],
                'accounts', 'from', 'to', 'accountId', 'canViewCost', 'sourceLabels',
            ]])
            ->assertJsonPath('data.byAccount.0.name', 'Toko Alfa')
            ->assertJsonPath('data.total.cost', 43210);

        $viewer = $this->next(route('admin.channels.profit.index'), $this->viewer)->assertOk()->assertJsonPath('data.canViewCost', false);
        $this->assertArrayNotHasKey('cost', $viewer->json('data.total'));
        $this->assertArrayNotHasKey('profit', $viewer->json('data.total'));
        $this->assertArrayNotHasKey('cost', $viewer->json('data.rows.'.$order->id));
        $this->assertArrayNotHasKey('cost', $viewer->json('data.byAccount.0'));
        $this->assertStringNotContainsString('43210', $viewer->getContent());
        $this->assertStringNotContainsString('Budi Pembeli', $viewer->getContent());
    }

    public function test_profit_show_sends_manual_values_to_everyone_and_cost_only_with_permission(): void
    {
        $order = $this->order();

        $this->next(route('admin.channels.profit.show', $order))
            ->assertOk()
            ->assertJsonPath('view', 'admin.channels.profit-show')
            ->assertJsonStructure(['data' => [
                'order' => ['id', 'external_order_id', 'ordered_at', 'manual_note', 'items' => [['id', 'name', 'quantity', 'unit_price', 'unit_cost', 'product' => ['sku']]], 'account' => ['name']],
                'row' => ['revenue', 'fee', 'shipping', 'other', 'cost', 'profit', 'settlement', 'source'],
                'manual' => ['fee', 'shipping', 'other', 'note'], 'canViewCost', 'canUpdate', 'sourceLabels',
            ]])
            ->assertJsonPath('data.manual.other', '2500.00');

        $viewer = $this->next(route('admin.channels.profit.show', $order), $this->viewer)
            ->assertOk()
            ->assertJsonPath('data.manual.other', '2500.00')
            ->assertJsonPath('data.manual.note', 'Bubble wrap')
            ->assertJsonPath('data.canUpdate', true);
        $this->assertArrayNotHasKey('cost', $viewer->json('data.row'));
        $this->assertArrayNotHasKey('profit', $viewer->json('data.row'));
        $this->assertArrayNotHasKey('unit_cost', $viewer->json('data.order.items.0'));
        $this->assertStringNotContainsString('43210', $viewer->getContent());
    }

    /* ----------------------------------------------- retur & log -- */

    public function test_returns_page_sends_labels_and_counts(): void
    {
        $this->inA(fn () => ChannelReturn::create([
            'channel_account_id' => $this->shop->id, 'external_return_id' => 'RET-1', 'external_order_id' => 'PESANAN-A',
            'status' => 'requested', 'reason' => 'damaged', 'items' => [['quantity' => 2], ['quantity' => 1]], 'external_created_at' => now(),
        ])->forceFill(['link_status' => ChannelReturn::LINK_NEEDS_MAPPING])->save());

        $this->next(route('admin.channels.returns.index'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.channels.returns')
            ->assertJsonStructure(['data' => [
                'returns' => ['data' => [['id', 'external_return_id', 'external_order_id', 'status', 'tracking_number', 'link_status', 'link_note',
                    'link_label', 'reason_label', 'item_quantity', 'channel_account_id', 'account' => ['name'], 'return_receipt']], 'meta'],
                'accounts', 'counts', 'linkLabels',
            ]])
            ->assertJsonPath('data.returns.data.0.reason_label', 'Barang rusak')
            ->assertJsonPath('data.returns.data.0.link_label', 'Perlu pemetaan SKU')
            ->assertJsonPath('data.returns.data.0.item_quantity', 3)
            ->assertJsonPath('data.counts.needs_mapping', 1);
    }

    public function test_logs_page_sends_runs_webhooks_and_labels_of_this_client_only(): void
    {
        $this->inA(function () {
            ChannelSyncRun::create(['channel_account_id' => $this->shop->id, 'operation' => 'orders_pull', 'trigger' => 'webhook', 'status' => 'failed', 'error' => 'Galat Alfa', 'items_count' => 3, 'started_at' => now()]);
            ChannelWebhookEvent::create(['channel_account_id' => $this->shop->id, 'event_type' => 'order_status', 'payload' => ['rahasia' => 'PAYLOAD-X'], 'fingerprint' => 'f1', 'status' => 'failed', 'attempts' => 2, 'error' => 'Gagal proses']);
        });

        $response = $this->next(route('admin.channels.logs.index', ['status' => 'problem']))
            ->assertOk()
            ->assertJsonPath('view', 'admin.channels.logs')
            ->assertJsonStructure(['data' => [
                'runs' => ['data' => [['id', 'started_at', 'operation', 'operation_label', 'trigger_label', 'status', 'status_label', 'items_count', 'summary', 'error', 'account' => ['name']]], 'meta'],
                'failedWebhooks' => [['id', 'event_type', 'external_order_id', 'attempts', 'error', 'created_at', 'account' => ['name']]],
                'accounts' => [['id', 'name', 'last_error']], 'operations', 'labels' => ['operations', 'statuses'],
            ]])
            ->assertJsonPath('data.runs.data.0.trigger_label', 'notifikasi toko')
            ->assertJsonPath('data.accounts.0.last_error', 'Batas panggilan');

        $this->assertStringNotContainsString('Galat Beta', $response->getContent());
        $this->assertStringNotContainsString('PAYLOAD-X', $response->getContent());
        $this->assertNoSecrets($response);
    }

    /* ------------------------------------------------ persetujuan -- */

    private function submittedInbound(): Inbound
    {
        $inbound = $this->inA(function () {
            $supplier = Supplier::create(['code' => 'SUP-1', 'name' => 'Pemasok']);
            $inbound = Inbound::create(['code' => 'IN-0001', 'date' => now(), 'supplier_id' => $supplier->id, 'status' => Inbound::STATUS_DRAFT]);
            $inbound->items()->create(['product_id' => $this->kaos->id, 'quantity' => 4]);

            return $inbound;
        });
        $this->actingAs($this->staff)->post(route('admin.inbounds.submit', $inbound))->assertSessionHas('success');

        return $inbound;
    }

    public function test_approvals_page_sends_groups_with_documents_and_types(): void
    {
        $inbound = $this->submittedInbound();

        $this->next(route('admin.approvals.index'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.approvals.index')
            ->assertJsonStructure(['data' => [
                'groups' => ['inbound' => ['key', 'label', 'icon', 'permission', 'route', 'documents' => ['data' => [['id', 'code', 'date', 'submitted_at', 'submitter' => ['name'], 'items' => [['quantity', 'product' => ['sku', 'name', 'unit']]]]], 'meta']]],
                'total', 'types' => [['key', 'label', 'icon']],
            ]])
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.groups.inbound.documents.data.0.code', 'IN-0001')
            ->assertJsonCount(6, 'data.types');

        $this->next(route('admin.approvals.index', ['type' => 'opname']))
            ->assertOk()->assertJsonPath('data.total', 0);
    }

    public function test_rejecting_without_reason_is_a_field_error(): void
    {
        $inbound = $this->submittedInbound();

        $this->actingAs($this->admin)
            ->postJson(route('admin.approvals.reject', ['inbound', $inbound->id]), ['rejection_reason' => ''], ['X-Paketpas-Client' => 'next'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('rejection_reason');
    }
}
