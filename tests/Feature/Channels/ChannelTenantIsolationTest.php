<?php

namespace Tests\Feature\Channels;

use App\Channels\ChannelOrderIngestor;
use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\ChannelOrder;
use App\Models\ChannelOrderItem;
use App\Models\ChannelStockSync;
use App\Models\ChannelSyncRun;
use App\Models\ChannelWebhookEvent;
use App\Models\Product;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/**
 * Setiap tabel channel: klien A tidak melihat dan tidak bisa menyentuh data
 * channel klien B, walau nomor pesanan/produk marketplace-nya sama persis.
 */
class ChannelTenantIsolationTest extends TestCase
{
    use InteractsWithChannels;
    use RefreshDatabase;

    private Tenant $tenantB;

    private ChannelAccount $accountA;

    private ChannelAccount $accountB;

    /** @var array<string, int> */
    private array $idsB = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeChannel();

        $this->accountA = $this->account('SHOP-A');
        $productA = $this->product('SKU-SAMA', 5);
        $this->listing($this->accountA, 'P-SAMA', $productA);
        app(ChannelOrderIngestor::class)->ingest($this->accountA, $this->orderData('ORDER-SAMA'));

        $this->tenantB = $this->makeTenant('klien-b');

        $this->as($this->tenantB, function () {
            $this->accountB = $this->account('SHOP-B');
            $productB = $this->product('SKU-SAMA', 50);
            $listing = $this->listing($this->accountB, 'P-SAMA', $productB);
            $order = app(ChannelOrderIngestor::class)->ingest($this->accountB, $this->orderData('ORDER-SAMA'));
            $run = ChannelSyncRun::create(['channel_account_id' => $this->accountB->id, 'operation' => 'stock_push', 'trigger' => 'manual', 'status' => 'success', 'started_at' => now()]);
            $sync = ChannelStockSync::create(['channel_account_id' => $this->accountB->id, 'channel_listing_id' => $listing->id, 'channel_sync_run_id' => $run->id, 'direction' => 'push', 'quantity' => 50, 'status' => 'sent']);
            $event = ChannelWebhookEvent::create(['channel_account_id' => $this->accountB->id, 'event_type' => 'order', 'payload' => [], 'fingerprint' => str_repeat('b', 64)]);

            $this->idsB = [
                'channel_accounts' => $this->accountB->id,
                'channel_listings' => $listing->id,
                'channel_orders' => $order->id,
                'channel_order_items' => $order->items()->value('id'),
                'channel_sync_runs' => $run->id,
                'channel_stock_syncs' => $sync->id,
                'channel_webhook_events' => $event->id,
            ];
        });
    }

    public function test_tenant_a_sees_none_of_tenant_bs_channel_rows_in_any_table(): void
    {
        $models = [
            'channel_accounts' => ChannelAccount::class,
            'channel_listings' => ChannelListing::class,
            'channel_orders' => ChannelOrder::class,
            'channel_order_items' => ChannelOrderItem::class,
            'channel_sync_runs' => ChannelSyncRun::class,
            'channel_stock_syncs' => ChannelStockSync::class,
            'channel_webhook_events' => ChannelWebhookEvent::class,
        ];

        foreach ($models as $table => $model) {
            $this->assertNotNull($this->idsB[$table], "Data B untuk {$table} tidak terbentuk.");
            $this->assertNull($model::find($this->idsB[$table]), "Tenant A bisa membaca {$table} milik B.");
            $this->assertSame(1, DB::table($table)->where('id', $this->idsB[$table])->where('tenant_id', $this->tenantB->id)->count());
        }

        $this->assertSame(['SHOP-A'], ChannelAccount::pluck('external_shop_id')->all());
        $this->assertSame(1, ChannelOrder::where('external_order_id', 'ORDER-SAMA')->count());
        $this->assertSame(2, DB::table('channel_orders')->where('external_order_id', 'ORDER-SAMA')->count());
    }

    public function test_tables_are_empty_without_a_tenant(): void
    {
        $context = app(TenantContext::class);
        $context->setFallback(null);

        $this->assertSame(0, ChannelAccount::count());
        $this->assertSame(0, ChannelOrder::count());
        $this->assertSame(0, ChannelListing::count());
    }

    public function test_tenant_a_cannot_attach_rows_to_tenant_bs_account_or_products(): void
    {
        $productB = $this->as($this->tenantB, fn () => Product::where('sku', 'SKU-SAMA')->first());

        $this->assertThrows(fn () => ChannelListing::create([
            'channel_account_id' => $this->accountB->id, 'external_product_id' => 'X',
        ]), LogicException::class);

        $this->assertThrows(fn () => ChannelListing::create([
            'channel_account_id' => $this->accountA->id, 'external_product_id' => 'X', 'product_id' => $productB->id,
        ]), LogicException::class);

        $this->assertThrows(fn () => ChannelOrder::create([
            'channel_account_id' => $this->accountB->id, 'external_order_id' => 'X', 'status' => 'to_ship',
        ]), LogicException::class);

        $this->assertThrows(fn () => ChannelSyncRun::create([
            'channel_account_id' => $this->accountB->id, 'operation' => 'x', 'trigger' => 'manual', 'status' => 'success', 'started_at' => now(),
        ]), LogicException::class);

        $this->assertThrows(fn () => ChannelWebhookEvent::create([
            'channel_account_id' => $this->accountB->id, 'event_type' => 'order', 'payload' => [], 'fingerprint' => str_repeat('c', 64),
        ]), LogicException::class);

        $orderB = $this->idsB['channel_orders'];
        $this->assertThrows(fn () => ChannelOrderItem::create([
            'channel_order_id' => $orderB, 'quantity' => 1,
        ]), LogicException::class);
    }

    public function test_tenant_a_cannot_update_or_delete_tenant_b_rows_by_id(): void
    {
        $this->assertSame(0, ChannelAccount::whereKey($this->accountB->id)->update(['name' => 'dibajak']));
        $this->assertSame(0, ChannelOrder::whereKey($this->idsB['channel_orders'])->delete());
        $this->assertSame('Toko SHOP-B', DB::table('channel_accounts')->where('id', $this->accountB->id)->value('name'));
        $this->assertSame(1, DB::table('channel_orders')->where('id', $this->idsB['channel_orders'])->count());
    }

    public function test_one_marketplace_shop_can_belong_to_only_one_tenant(): void
    {
        $this->expectException(UniqueConstraintViolationException::class);

        ChannelAccount::create(['channel' => 'fake', 'external_shop_id' => 'SHOP-B', 'name' => 'Rebut toko B']);
    }

    public function test_ingesting_the_same_order_id_does_not_touch_the_other_tenants_order(): void
    {
        app(ChannelOrderIngestor::class)->ingest($this->accountA, $this->orderData('ORDER-SAMA', 'cancelled', updatedAt: now()->addMinute()));

        $this->assertSame('cancelled', ChannelOrder::where('external_order_id', 'ORDER-SAMA')->value('status'));
        $this->assertSame('to_ship', DB::table('channel_orders')->where('id', $this->idsB['channel_orders'])->value('status'));
    }
}
