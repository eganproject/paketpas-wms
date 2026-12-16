<?php

namespace Tests\Feature\Channels;

use App\Channels\ChannelOrderFulfillment;
use App\Channels\ChannelOrderIngestor;
use App\Channels\ChannelStockCalculator;
use App\Channels\Data\ChannelOrderData;
use App\Channels\Data\ChannelOrderItemData;
use App\Jobs\Channels\PullChannelOrders;
use App\Jobs\Channels\PushChannelStock;
use App\Models\ChannelAccount;
use App\Models\ChannelOrder;
use App\Models\Outbound;
use App\Models\Product;
use App\Models\ShipmentOrder;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Pesanan Shopee/TikTok langsung menjadi pesanan gudang (tanpa Import Resi)
 * dan stoknya dicadangkan tepat sekali per pesanan, di setiap tahap.
 */
class ChannelFulfillmentTest extends TestCase
{
    use InteractsWithChannels;
    use RefreshDatabase;

    protected User $admin;

    protected ChannelAccount $shop;

    protected Product $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeChannel();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();

        $this->shop = $this->account('SHOP-A');
        $this->item = $this->product('SKU-A', 10);
        $this->listing($this->shop, 'P-1', $this->item);
    }

    /* ------------------------------------------- masuk ke gudang ------- */

    public function test_a_paid_order_with_a_waybill_becomes_one_warehouse_order(): void
    {
        $this->ingest('ORD-1', tracking: 'SPX111', qty: 2);

        $shipment = ShipmentOrder::where('tracking_number', 'SPX111')->sole();
        $this->assertSame('ORD-1', $shipment->order_number);
        $this->assertSame(2, (int) $shipment->items()->sum('quantity'));
        $this->assertSame($this->item->id, $shipment->items()->value('product_id'));
        $this->assertSame($shipment->id, ChannelOrder::where('external_order_id', 'ORD-1')->value('shipment_order_id'));
    }

    public function test_the_same_order_from_webhook_and_polling_is_counted_once(): void
    {
        $this->ingest('ORD-1', tracking: 'SPX111', qty: 2, updatedAt: now()->subMinute());
        $this->ingest('ORD-1', tracking: 'SPX111', qty: 2, updatedAt: now()->subMinute()); // webhook ulang
        $this->ingest('ORD-1', tracking: 'SPX111', qty: 2, updatedAt: now()); // polling

        $this->assertSame(1, ShipmentOrder::count());
        $this->assertSame(1, ChannelOrder::count());
        $this->assertSame(8, $this->free());
    }

    public function test_unpaid_unmapped_or_waybill_less_orders_wait_but_still_hold_stock(): void
    {
        $this->ingest('ORD-UNPAID', status: 'unpaid', tracking: 'SPX1');
        $this->ingest('ORD-NO-RESI', tracking: null);
        $this->ingest('ORD-UNMAPPED', tracking: 'SPX3', productId: 'P-BARU', sku: 'SKU-LAIN');

        $this->assertSame(0, ShipmentOrder::count());
        $this->assertSame(8, $this->free(), 'Dua pesanan terpetakan menahan 1 unit masing-masing.');

        // Resi terbit kemudian: pesanan masuk gudang tanpa cadangan ganda.
        $this->ingest('ORD-NO-RESI', tracking: 'SPX2', updatedAt: now()->addMinute());
        $this->assertSame(1, ShipmentOrder::count());
        $this->assertSame(8, $this->free());

        // SKU dipetakan belakangan: pesanan yang menunggu ikut masuk.
        $this->listing($this->shop, 'P-BARU', $this->item);
        app(ChannelOrderFulfillment::class)->retryWaiting($this->shop->id);

        $this->assertNotNull(ShipmentOrder::where('tracking_number', 'SPX3')->first());
        $this->assertSame(7, $this->free());
    }

    public function test_an_order_already_shipped_before_paketpas_saw_its_waybill_still_reaches_the_warehouse(): void
    {
        // Diatur kirim dan diangkut kurir lewat Seller Center sebelum sinkron
        // berikutnya: stoknya tetap harus tertahan dan diproses gudang.
        $this->travel(1)->minutes();
        $this->ingest('ORD-LATE', status: 'shipped', tracking: 'SPX-LATE', qty: 3, orderedAt: now());

        $this->assertNotNull(ShipmentOrder::where('tracking_number', 'SPX-LATE')->first());
        $this->assertSame(7, $this->free());
    }

    public function test_orders_shipped_before_the_shop_was_connected_stay_out_of_the_warehouse(): void
    {
        $this->ingest('ORD-OLD', status: 'shipped', tracking: 'SPX-OLD', orderedAt: now()->subDays(2));

        $this->assertSame(0, ShipmentOrder::count());
        $this->assertSame(10, $this->free());
    }

    public function test_an_unknown_marketplace_status_is_flagged_without_moving_the_order(): void
    {
        $this->ingest('ORD-1', tracking: null, updatedAt: now()->subMinute());
        $this->ingest('ORD-NEW', status: ChannelOrder::STATUS_UNKNOWN, tracking: 'SPX9');
        $this->ingest('ORD-1', status: ChannelOrder::STATUS_UNKNOWN, tracking: null);

        $old = ChannelOrder::where('external_order_id', 'ORD-1')->sole();
        $this->assertSame(ChannelOrder::STATUS_TO_SHIP, $old->status, 'tetap pada status terakhir yang dikenal');
        $this->assertStringContainsString('belum dikenal', (string) $old->sync_error);
        $this->assertSame(ChannelOrder::STATUS_UNKNOWN, ChannelOrder::where('external_order_id', 'ORD-NEW')->value('status'));
        $this->assertSame(0, ShipmentOrder::count(), 'status asing tidak masuk gudang');
        $this->assertSame(8, $this->free(), 'tetapi tetap menahan stok');
    }

    public function test_an_old_imported_waybill_is_linked_instead_of_duplicated(): void
    {
        $legacy = \App\Models\ShipmentOrder::create(['tracking_number' => 'SPX111', 'marketplace' => 'Shopee', 'order_date' => now()]);

        $this->ingest('ORD-1', tracking: 'SPX111');

        $this->assertSame(1, ShipmentOrder::count());
        $this->assertSame($legacy->id, ChannelOrder::value('shipment_order_id'));

        // Pesanan toko lain dengan resi sama tidak dirampas ke pesanan itu.
        $other = $this->account('SHOP-B');
        $this->listing($other, 'P-1', $this->item);
        $this->ingest('ORD-2', tracking: 'SPX111', account: $other);

        $second = ChannelOrder::where('external_order_id', 'ORD-2')->sole();
        $this->assertNull($second->shipment_order_id);
        $this->assertStringContainsString('SPX111', (string) $second->sync_error);
    }

    /* ------------------------------------------------- batal ----------- */

    public function test_a_marketplace_cancellation_releases_the_reservation(): void
    {
        $this->ingest('ORD-1', tracking: 'SPX111', qty: 3);
        $this->scanAtStation('SPX111'); // dokumen gudang draf
        $this->assertSame(7, $this->free());

        $this->ingest('ORD-1', status: 'cancelled', tracking: 'SPX111', qty: 3, updatedAt: now()->addMinute());

        $shipment = ShipmentOrder::sole();
        $this->assertTrue($shipment->isCancelled());
        $this->assertFalse($shipment->isCancelledByHand());
        $this->assertSame(10, $this->free());

        // Marketplace membatalkan pembatalan: cadangan kembali, sekali saja.
        $this->ingest('ORD-1', tracking: 'SPX111', qty: 3, updatedAt: now()->addMinutes(2));
        $this->assertFalse($shipment->refresh()->isCancelled());
        $this->assertSame(7, $this->free());
    }

    public function test_a_pending_document_is_pulled_back_when_the_order_is_cancelled(): void
    {
        $this->ingest('ORD-1', tracking: 'SPX111');
        $outbound = $this->scanAtStation('SPX111');
        $outbound->forceFill(['status' => Outbound::STATUS_PENDING, 'submitted_at' => now()])->save();

        $this->ingest('ORD-1', status: 'cancelled', tracking: 'SPX111', updatedAt: now()->addMinute());

        $this->assertSame(Outbound::STATUS_DRAFT, $outbound->refresh()->status);
    }

    /* ------------------------------------------ cadangan per tahap ------ */

    public function test_stock_is_held_once_from_order_to_handover(): void
    {
        $this->ingest('ORD-1', tracking: 'SPX111', qty: 2);
        $this->assertSame(8, $this->free(), 'pesanan gudang tanpa dokumen');

        $outbound = $this->scanAtStation('SPX111');
        $this->assertSame(8, $this->free(), 'dokumen draf di QC Kemas');

        $this->scanItems($outbound, 2);
        $this->actingAs($this->admin)
            ->postJson(route('admin.outbounds.handover.scan'), ['code' => 'SPX111'])
            ->assertOk()
            ->assertJsonPath('shipped', true);

        $this->assertSame(8, $this->item->refresh()->stock, 'stok dikurangi saat serah terima');
        $this->assertSame(8, $this->free(), 'sudah terkirim, tidak dicadangkan lagi');

        // Marketplace melaporkan dikirim: tetap tidak dihitung dua kali.
        $this->ingest('ORD-1', status: 'shipped', tracking: 'SPX111', qty: 2, updatedAt: now()->addMinute());
        $this->assertSame(8, $this->free());
    }

    public function test_shop_allocation_sees_the_same_free_stock(): void
    {
        $other = $this->account('SHOP-B');
        $otherListing = $this->listing($other, 'P-9', $this->item);
        $ownListing = $this->shop->listings()->sole();

        $this->ingest('ORD-1', tracking: 'SPX111', qty: 4);
        $calculator = app(ChannelStockCalculator::class);

        $this->assertSame([$ownListing->id => 6], $calculator->forListings($this->shop, collect([$ownListing])));
        $this->assertSame([$otherListing->id => 6], $calculator->forListings($other, collect([$otherListing])));
    }

    public function test_orders_changes_queue_a_stock_push(): void
    {
        config(['channels.sync_enabled' => true]);
        $this->shop->forceFill(['stock_push_enabled' => true])->save();
        Queue::fake();

        $this->fake->addOrder('SHOP-A', new ChannelOrderData(
            externalOrderId: 'ORD-1',
            status: 'to_ship',
            items: [new ChannelOrderItemData(1, 'P-1', '', 'SKU-A')],
            trackingNumber: 'SPX111',
            updatedAt: now(),
        ));
        (new PullChannelOrders(1, $this->shop->id))->handle();

        $this->assertSame(1, ShipmentOrder::count());
        Queue::assertPushed(PushChannelStock::class, fn (PushChannelStock $job) => true);
    }

    /* ------------------------------------------------- tenant ---------- */

    public function test_another_clients_order_never_touches_this_warehouse(): void
    {
        $tenant = $this->makeTenant('klien-b');

        $this->as($tenant, function () {
            $shop = $this->account('SHOP-KLIEN-B');
            $this->listing($shop, 'P-1', $this->product('SKU-A', 5));
            $this->ingest('ORD-1', tracking: 'SPX111', qty: 5, account: $shop);
        });

        $this->ingest('ORD-1', tracking: 'SPX111', qty: 1);

        $this->assertSame(1, ShipmentOrder::count(), 'klien ini hanya melihat pesanannya sendiri');
        $this->assertSame(9, $this->free());
        $this->as($tenant, fn () => $this->assertSame(1, ShipmentOrder::count()));
    }

    /* --------------------------------------------- penjualan manual ---- */

    public function test_a_manual_sale_goes_through_the_station_and_handover(): void
    {
        $outbound = Outbound::create([
            'code' => Outbound::nextCode(),
            'date' => now(),
            'type' => Outbound::TYPE_REGULAR,
            'recipient' => 'Toko Sebelah',
            'status' => Outbound::STATUS_DRAFT,
        ]);
        $outbound->items()->create(['product_id' => $this->item->id, 'quantity' => 2]);

        $this->actingAs($this->admin)
            ->postJson(route('admin.outbounds.marketplace.store'), ['code' => strtolower($outbound->code)])
            ->assertOk()
            ->assertJsonPath('outbound.id', $outbound->id);

        $this->assertTrue($outbound->refresh()->usesPackingFlow());
        $this->scanItems($outbound, 2);

        $this->actingAs($this->admin)
            ->postJson(route('admin.outbounds.handover.scan'), ['code' => $outbound->code])
            ->assertOk()
            ->assertJsonPath('shipped', true);

        $this->assertTrue($outbound->refresh()->isPosted());
        $this->assertSame(8, $this->item->refresh()->stock);
    }

    /* ------------------------------------------- atur kirim & label ---- */

    public function test_arranging_shipment_is_off_by_default(): void
    {
        $this->ingest('ORD-1', tracking: null);
        $order = ChannelOrder::sole();

        $this->actingAs($this->admin)->post(route('admin.channels.orders.ship', $order))->assertNotFound();
        $this->actingAs($this->admin)->get(route('admin.channels.orders.index'))
            ->assertOk()
            ->assertDontSee(route('admin.channels.orders.ship', $order), false);
        $this->assertSame([], $this->fake->shipments);
    }

    public function test_arranging_shipment_brings_the_waybill_and_the_label(): void
    {
        config(['channels.sync_enabled' => true, 'channels.fulfillment.shipping_enabled' => true]);
        Storage::fake('local');
        $this->ingest('ORD-1', tracking: null);
        $order = ChannelOrder::sole();
        $this->fake->issueTracking['SHOP-A|ORD-1'] = 'SPX777';
        $this->fake->labels['SHOP-A|ORD-1'] = '%PDF-label';

        $this->actingAs($this->admin)->get(route('admin.channels.orders.index'));

        $this->actingAs($this->admin)->post(route('admin.channels.orders.ship', $order))->assertRedirect();

        $order->refresh();
        $this->assertSame('SPX777', $order->tracking_number);
        $this->assertNotNull($order->shipping_arranged_at);
        $this->assertNotNull($order->shipment_order_id, 'resi terbit: langsung masuk gudang');
        $this->assertSame(9, $this->free());

        $this->actingAs($this->admin)->get(route('admin.channels.orders.label', $order))->assertOk();
        Storage::disk('local')->assertExists("tenants/{$order->tenant_id}/channel-labels/{$order->id}.pdf");

        // Sudah ada resi: tidak bisa diatur dua kali.
        $this->actingAs($this->admin)->post(route('admin.channels.orders.ship', $order))->assertRedirect();
        $this->assertCount(1, $this->fake->shipments);
    }


    public function test_bulk_labels_come_back_in_the_chosen_order_and_are_kept_for_reprints(): void
    {
        config(['channels.sync_enabled' => true, 'channels.fulfillment.shipping_enabled' => true]);
        Storage::fake('local');
        $this->ingest('ORD-1', tracking: 'SPX1');
        $this->ingest('ORD-2', tracking: 'SPX2');
        $this->ingest('ORD-3', tracking: 'SPX3');
        $this->ingest('ORD-NO-RESI', tracking: null);
        $this->fake->labels['SHOP-A|ORD-1'] = '%PDF-1';
        $this->fake->labels['SHOP-A|ORD-2'] = '%PDF-2';
        // ORD-3: label belum siap di marketplace.
        $ids = ChannelOrder::query()->orderBy('id')->pluck('id', 'external_order_id');
        $chosen = [$ids['ORD-2'], $ids['ORD-3'], $ids['ORD-1'], $ids['ORD-NO-RESI']];

        $response = $this->actingAs($this->admin)->postJson(route('admin.channels.orders.labels'), ['ids' => $chosen])->assertOk();

        $this->assertSame(['%PDF-2', '%PDF-1'], array_map('base64_decode', array_column($response->json('files'), 'pdf')));
        $this->assertSame([$ids['ORD-2'], $ids['ORD-1']], $response->json('printed'));
        $this->assertSame(['ORD-3'], $response->json('pending'));
        $this->assertSame(['ORD-NO-RESI'], array_keys($response->json('failed')));
        $this->assertStringStartsWith('2 label siap dicetak', $response->json('message'));
        Storage::disk('local')->assertExists('tenants/'.$this->shop->tenant_id.'/channel-labels/'.$ids['ORD-1'].'.pdf');

        // Cetak ulang: dari simpanan, tanpa memanggil marketplace lagi.
        $calls = $this->fake->callCount('shippingLabel');
        $this->actingAs($this->admin)->postJson(route('admin.channels.orders.labels'), ['ids' => [$ids['ORD-1'], $ids['ORD-2']]])
            ->assertOk()
            ->assertJsonPath('printed', [$ids['ORD-1'], $ids['ORD-2']]);
        $this->assertSame($calls, $this->fake->callCount('shippingLabel'));
    }

    public function test_bulk_labels_are_off_with_shipping_and_capped_per_request(): void
    {
        $this->ingest('ORD-1', tracking: 'SPX1');
        $id = ChannelOrder::sole()->id;

        $this->actingAs($this->admin)->postJson(route('admin.channels.orders.labels'), ['ids' => [$id]])->assertNotFound();

        config(['channels.sync_enabled' => true, 'channels.fulfillment.shipping_enabled' => true, 'channels.fulfillment.max_batch' => 1]);
        $this->actingAs($this->admin)->postJson(route('admin.channels.orders.labels'), ['ids' => [$id, $id]])->assertUnprocessable();
    }

    public function test_rollback_is_refused_while_shop_orders_exist(): void
    {
        $this->ingest('ORD-1', tracking: 'SPX111');
        // Migrasi sesudahnya (hapus Pre Order & Import Resi) dibatalkan dulu,
        // seperti urutan migrate:rollback.
        (require database_path('migrations/2026_12_17_000001_drop_pre_order_and_shipment_import.php'))->down();
        $migration = require database_path('migrations/2026_12_16_000001_link_channel_orders_to_packing.php');

        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    /* ----------------------------------------------------- bantu ------- */

    protected function ingest(
        string $id,
        string $status = 'to_ship',
        ?string $tracking = 'SPX000',
        int $qty = 1,
        string $productId = 'P-1',
        string $sku = 'SKU-A',
        ?ChannelAccount $account = null,
        $updatedAt = null,
        $orderedAt = null,
    ): void {
        app(ChannelOrderIngestor::class)->ingest($account ?? $this->shop, new ChannelOrderData(
            externalOrderId: $id,
            status: $status,
            items: [new ChannelOrderItemData($qty, $productId, '', $sku, 'Barang', '10000')],
            buyerName: 'Pembeli',
            totalAmount: '10000',
            trackingNumber: $tracking,
            orderedAt: $orderedAt ?? now()->subHour(),
            updatedAt: $updatedAt ?? now(),
        ));
    }

    protected function free(): int
    {
        return (int) app(ChannelStockCalculator::class)->available(collect([$this->item->id]))->get($this->item->id);
    }

    protected function scanAtStation(string $code): Outbound
    {
        $response = $this->actingAs($this->admin)
            ->postJson(route('admin.outbounds.marketplace.store'), ['code' => $code])
            ->assertOk();

        return Outbound::findOrFail($response->json('outbound.id'));
    }

    protected function scanItems(Outbound $outbound, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->actingAs($this->admin)
                ->postJson(route('admin.outbounds.scan.item', $outbound), ['code' => $this->item->sku])
                ->assertOk();
        }
    }
}
