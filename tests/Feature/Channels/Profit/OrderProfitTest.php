<?php

namespace Tests\Feature\Channels\Profit;

use App\Channels\ChannelOrderIngestor;
use App\Channels\Data\ChannelOrderData;
use App\Channels\Data\ChannelOrderItemData;
use App\Channels\Data\OrderFinanceData;
use App\Channels\OrderProfitCalculator;
use App\Channels\ProfitReport;
use App\Jobs\Channels\PullChannelOrderFinance;
use App\Models\AppSetting;
use App\Models\ChannelAccount;
use App\Models\ChannelOrder;
use App\Models\Product;
use App\Models\ShipmentOrderItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Channels\InteractsWithChannels;
use Tests\TestCase;

/**
 * Perhitungan laba per pesanan, HPP yang dicatat saat pesanan masuk,
 * dan tarikan rincian dana dari marketplace (palsu).
 */
class OrderProfitTest extends TestCase
{
    use InteractsWithChannels;
    use RefreshDatabase;

    private ChannelAccount $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeChannel();
        // Kirim stok & tarik dana hanya jalan bila saklar utama menyala.
        config(['channels.sync_enabled' => true]);
        $this->shop = $this->account('SHOP-1', ['order_sync_enabled' => true]);
    }

    private function ingest(string $id, string $status, array $items, ?string $subtotal = null): ChannelOrder
    {
        return app(ChannelOrderIngestor::class)->ingest($this->shop, new ChannelOrderData(
            externalOrderId: $id, status: $status, items: $items, subtotalAmount: $subtotal,
            orderedAt: now()->subDay(), updatedAt: now(),
        ))->load('items');
    }

    public function test_bundle_cost_comes_from_its_components_and_is_kept_on_later_updates(): void
    {
        $this->product('KOMP-1', 10, ['cost' => 10000]);
        $this->product('KOMP-2', 10, ['cost' => 2500]);
        $this->bundle('PAKET', ['KOMP-1' => 1, 'KOMP-2' => 2]);
        $this->product('KAOS', 10, ['cost' => 30000]);

        $order = $this->ingest('O-1', 'to_ship', [
            new ChannelOrderItemData(2, 'P-PAKET', '', 'PAKET', 'Paket', '25000.00'),
            new ChannelOrderItemData(1, 'P-KAOS', '', 'KAOS', 'Kaos', '50000.00', '5000.00'),
        ]);

        $this->assertSame(['15000.00', '30000.00'], $order->items->pluck('unit_cost')->all());

        // HPP master berubah lalu status pesanan berubah: HPP pesanan tetap.
        Product::where('sku', 'KOMP-1')->first()->forceFill(['cost' => 99999])->save();
        $order = $this->ingest('O-1', 'completed', [
            new ChannelOrderItemData(2, 'P-PAKET', '', 'PAKET', 'Paket', '25000.00'),
            new ChannelOrderItemData(1, 'P-KAOS', '', 'KAOS', 'Kaos', '50000.00', '5000.00'),
        ]);
        $this->assertSame(['15000.00', '30000.00'], $order->items->pluck('unit_cost')->all());

        $row = app(OrderProfitCalculator::class)->forOrder($order);
        // Penjualan 2×25.000 + 50.000 − 5.000 = 95.000; HPP 2×15.000 + 30.000 = 60.000.
        $this->assertSame(95000.0, $row['revenue']);
        $this->assertSame(60000.0, $row['cost']);
        $this->assertSame(35000.0, $row['profit']);
        $this->assertTrue($row['fee_estimated']);
    }

    public function test_marketplace_finance_then_manual_values_take_priority(): void
    {
        $this->product('KAOS', 10, ['cost' => 30000]);
        $order = $this->ingest('O-1', 'completed', [new ChannelOrderItemData(1, 'P-KAOS', '', 'KAOS', 'Kaos', '100000.00')]);
        $calc = app(OrderProfitCalculator::class);

        // Data marketplace: potongan 8.000, ongkir 2.000, dana masuk 87.000 (voucher penjual 3.000).
        $order->forceFill(['fee_amount' => 8000, 'shipping_cost_amount' => 2000, 'settlement_amount' => 87000, 'finance_synced_at' => now()])->save();
        $row = $calc->forOrder($order->refresh()->load('items'));
        $this->assertSame([8000.0, 2000.0, 3000.0, 57000.0, 'marketplace'], [$row['fee'], $row['shipping'], $row['other'], $row['profit'], $row['source']]);
        // Laba = dana diterima − HPP.
        $this->assertSame(87000.0 - 30000.0, $row['profit']);

        $order->forceFill(['manual_fee_amount' => 10000, 'manual_other_cost' => 0])->save();
        $row = $calc->forOrder($order->refresh()->load('items'));
        $this->assertSame([10000.0, 2000.0, 0.0, 58000.0, 'manual'], [$row['fee'], $row['shipping'], $row['other'], $row['profit'], $row['source']]);
    }

    public function test_fee_is_estimated_from_the_business_summary_percent_without_finance_data(): void
    {
        $this->product('KAOS', 10, ['cost' => 30000]);
        AppSetting::put(AppSetting::MARKETPLACE_FEES, json_encode(['Fake' => 10]));
        $order = $this->ingest('O-1', 'to_ship', [new ChannelOrderItemData(1, 'P-KAOS', '', 'KAOS', 'Kaos', '100000.00')]);

        $row = app(OrderProfitCalculator::class)->forOrder($order);
        $this->assertSame([10000.0, true, 'estimate', 60000.0], [$row['fee'], $row['fee_estimated'], $row['source'], $row['profit']]);
    }

    public function test_missing_cost_leaves_profit_empty_instead_of_zero(): void
    {
        $this->product('TANPA-HPP', 10);
        $order = $this->ingest('O-1', 'to_ship', [new ChannelOrderItemData(1, 'P-X', '', 'TANPA-HPP', 'X', '10000.00')]);

        $row = app(OrderProfitCalculator::class)->forOrder($order);
        $this->assertTrue($row['missing_cost']);
        $this->assertNull($row['cost']);
        $this->assertNull($row['profit']);
    }

    public function test_finance_job_reads_completed_orders_once_and_never_touches_manual_values(): void
    {
        $this->product('KAOS', 10, ['cost' => 30000]);
        $done = $this->ingest('O-1', 'completed', [new ChannelOrderItemData(1, 'P-KAOS', '', 'KAOS', 'Kaos', '100000.00')]);
        $open = $this->ingest('O-2', 'to_ship', [new ChannelOrderItemData(1, 'P-KAOS', '', 'KAOS', 'Kaos', '100000.00')]);
        $done->forceFill(['manual_fee_amount' => 1234])->save();

        $this->fake->finance['SHOP-1|O-1'] = new OrderFinanceData('8000.00', '2000.00', '90000.00', ['commission_fee' => '-8000.00']);
        $this->fake->finance['SHOP-1|O-2'] = new OrderFinanceData('1.00', '1.00', '1.00');

        (new PullChannelOrderFinance(1, $this->shop->id))->handle();

        $done->refresh();
        $this->assertSame(['8000.00', '2000.00', '90000.00', '1234.00'], [$done->fee_amount, $done->shipping_cost_amount, $done->settlement_amount, $done->manual_fee_amount]);
        $this->assertNotNull($done->finance_synced_at);
        $this->assertNull($open->refresh()->finance_synced_at);

        (new PullChannelOrderFinance(1, $this->shop->id))->handle();
        $this->assertSame(1, $this->fake->callCount('fetchOrderFinance'));
    }

    public function test_finance_job_calls_nothing_while_the_master_switch_is_off(): void
    {
        config(['channels.sync_enabled' => false]);

        (new PullChannelOrderFinance(1, $this->shop->id))->handle();

        $this->assertSame(0, $this->fake->callCount('fetchOrderFinance'));
    }

    public function test_seller_voucher_is_its_own_cost_and_paid_out_money_beats_the_expected_settlement(): void
    {
        $this->product('KAOS', 10, ['cost' => 30000]);
        $order = $this->ingest('O-1', 'completed', [new ChannelOrderItemData(1, 'P-KAOS', '', 'KAOS', 'Kaos', '100000.00')]);
        $calc = app(OrderProfitCalculator::class);

        // Shopee: potongan 8.000, ongkir 2.000, voucher toko 5.000, dana seharusnya 85.000.
        $order->forceFill([
            'fee_amount' => 8000, 'shipping_cost_amount' => 2000, 'settlement_amount' => 85000, 'finance_synced_at' => now(),
            'finance_breakdown' => ['voucher_from_seller' => '-5000.00', 'escrow_amount' => '85000.00'],
        ])->save();
        $row = $calc->forOrder($order->refresh()->load('items'));
        $this->assertSame([5000.0, 0.0, 55000.0, 'marketplace'], [$row['voucher'], $row['other'], $row['profit'], $row['source']]);

        // Dana yang benar-benar cair (Rekonsiliasi Dana) lebih kecil 1.500: selisihnya jadi biaya lain.
        $order->forceFill(['payout_amount' => 83500, 'payout_released_at' => now()])->save();
        $row = $calc->forOrder($order->refresh()->load('items'));
        $this->assertSame([1500.0, 53500.0, 83500.0, 'payout'], [$row['other'], $row['profit'], $row['received'], $row['source']]);

        // Isian manual voucher mengalahkan data marketplace.
        $order->forceFill(['manual_voucher_amount' => 7000])->save();
        $row = $calc->forOrder($order->refresh()->load('items'));
        $this->assertSame([7000.0, 0.0, 53000.0, 'manual'], [$row['voucher'], $row['other'], $row['profit'], $row['source']]);
    }

    public function test_marketplace_line_discount_is_not_subtracted_twice(): void
    {
        $this->product('KAOS', 10, ['cost' => 30000]);
        // Harga asli 60.000, dibayar 50.000 per unit (diskon 10.000 × 2).
        $order = $this->ingest('O-1', 'completed', [new ChannelOrderItemData(2, 'P-KAOS', '', 'KAOS', 'Kaos', '60000.00', '20000.00')]);

        $this->assertSame(100000.0, app(OrderProfitCalculator::class)->forOrder($order)['revenue']);
    }

    public function test_report_splits_order_costs_over_skus_and_finds_losing_ones(): void
    {
        $this->product('UNTUNG', 50, ['cost' => 20000]);
        $this->product('RUGI', 50, ['cost' => 45000]);
        // 60.000 + 40.000; potongan 10.000 dibagi 6.000 / 4.000.
        $a = $this->ingest('O-1', 'completed', [
            new ChannelOrderItemData(1, 'P-U', '', 'UNTUNG', 'Untung', '60000.00'),
            new ChannelOrderItemData(1, 'P-R', '', 'RUGI', 'Rugi', '40000.00'),
        ]);
        $a->forceFill(['fee_amount' => 10000, 'shipping_cost_amount' => 0, 'finance_synced_at' => now()])->save();
        $this->ingest('O-2', 'completed', [new ChannelOrderItemData(1, 'P-R', '', 'RUGI', 'Rugi', '40000.00')]);
        $this->ingest('O-3', 'completed', [new ChannelOrderItemData(1, 'P-X', '', 'TAK-ADA', 'Belum dipetakan', '10000.00')]);

        $report = app(ProfitReport::class);
        $data = $report->build($report->query(now()->subDays(5), now(), null));
        $skus = collect($data['skus'])->keyBy('sku');

        // RUGI: 40.000 − 4.000 − 45.000 = −9.000 dan 40.000 − 45.000 = −5.000.
        $this->assertSame([-14000.0, 2, 2], [$skus['RUGI']['profit'], $skus['RUGI']['loss_orders'], $skus['RUGI']['units']]);
        $this->assertSame([34000.0, 6000.0], [$skus['UNTUNG']['profit'], $skus['UNTUNG']['fee']]);
        $this->assertFalse($skus['TAK-ADA']['mapped']);
        $this->assertSame(1, $skus['TAK-ADA']['missing_cost_units']);
        // Yang paling rugi di urutan pertama; yang tak ber-HPP paling akhir.
        $this->assertSame(['RUGI', 'UNTUNG', 'TAK-ADA'], array_values(array_map(fn ($s) => $s['sku'], $data['skus'])));

        $this->assertCount(1, $data['ids']['rugi']);
        $this->assertCount(1, $data['ids']['untung']);
        $this->assertCount(1, $data['ids']['tanpa_hpp']);
        $this->assertSame(1, $data['total']['loss_orders']);
    }

    public function test_old_rows_with_the_discount_counted_twice_are_repaired(): void
    {
        $this->product('KAOS', 10, ['cost' => 30000]);
        $order = app(ChannelOrderIngestor::class)->ingest($this->shop, new ChannelOrderData(
            externalOrderId: 'O-1', status: 'to_ship', trackingNumber: 'SPX-1', orderedAt: now()->subDay(), updatedAt: now(),
            items: [new ChannelOrderItemData(2, 'P-KAOS', '', 'KAOS', 'Kaos', '60000.00', '20000.00')],
        ))->refresh();
        $this->assertNotNull($order->shipment_order_id);
        $this->assertSame('100000.00', ShipmentOrderItem::query()->where('shipment_order_id', $order->shipment_order_id)->value('amount'));

        // Bentuk data lama: harga setelah diskon + diskon baris.
        $order->items()->update(['unit_price' => 50000]);
        ShipmentOrderItem::query()->where('shipment_order_id', $order->shipment_order_id)->update(['amount' => 80000]);

        (require database_path('migrations/2027_01_08_000002_fix_channel_item_discount_prices.php'))->up();

        $this->assertSame('60000.00', $order->items()->value('unit_price'));
        $this->assertSame('100000.00', ShipmentOrderItem::query()->where('shipment_order_id', $order->shipment_order_id)->value('amount'));
    }
}
