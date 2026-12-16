<?php

namespace Tests\Feature\Channels\Shopee;

use App\Channels\Shopee\ShopeeDriver;
use App\Channels\Shopee\ShopeeLogistics;
use App\Channels\Shopee\ShopeeReturns;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** Atur kirim, label resi berkelompok, dan retur dengan balasan tiruan. */
class ShopeeLogisticsTest extends TestCase
{
    use InteractsWithShopee;
    use RefreshDatabase;

    private ShopeeLogistics $logistics;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpShopee();
        Sleep::fake();
        $this->logistics = app(ShopeeLogistics::class);
    }

    public function test_shipping_options_list_methods_addresses_and_slots(): void
    {
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/logistics/get_shipping_parameter', ['response' => [
            'info_needed' => ['pickup' => ['address_id', 'pickup_time_id'], 'dropoff' => []],
            'pickup' => ['address_list' => [[
                'address_id' => 11, 'address' => 'Jl. Gudang 1', 'city' => 'Bandung', 'state' => 'Jawa Barat',
                'time_slot_list' => [['pickup_time_id' => 'slot-1', 'date' => 1765900000, 'time_text' => '09:00-12:00']],
            ]]],
        ]]);

        $options = $this->logistics->shippingOptions($account, 'SN1');

        $this->assertSame(['pickup', 'dropoff'], $options['methods']);
        $this->assertSame(11, $options['pickup_addresses'][0]['address_id']);
        $this->assertSame('Jl. Gudang 1, Bandung, Jawa Barat', $options['pickup_addresses'][0]['address']);
        $this->assertSame('slot-1', $options['pickup_addresses'][0]['time_slots'][0]['pickup_time_id']);
    }

    public function test_ship_order_sends_the_chosen_method_and_drops_an_unneeded_package_number(): void
    {
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/logistics/ship_order',
            ['error' => 'logistics.package_not_need_pacakge_number', 'message' => 'no package'],
            ['response' => []],
        );

        $this->logistics->shipOrder($account, 'SN1', 'pickup', ['address_id' => 11, 'pickup_time_id' => 'slot-1'], 'PKG-1');

        $calls = $this->shopeeCalls('/api/v2/logistics/ship_order');
        $this->assertSame(['order_sn' => 'SN1', 'package_number' => 'PKG-1', 'pickup' => ['address_id' => 11, 'pickup_time_id' => 'slot-1']], $calls[0]->data());
        $this->assertSame(['order_sn' => 'SN1', 'pickup' => ['address_id' => 11, 'pickup_time_id' => 'slot-1']], $calls[1]->data());
    }

    public function test_dropoff_without_details_sends_an_empty_object(): void
    {
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/logistics/ship_order', ['response' => []]);

        $this->logistics->shipOrder($account, 'SN1', 'dropoff');

        $this->assertStringContainsString('"dropoff":{}', $this->shopeeCalls('/api/v2/logistics/ship_order')[0]->body());
    }

    public function test_an_unknown_shipping_method_is_refused_locally(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->logistics->shipOrder($this->shopeeAccount(), 'SN1', 'teleport');
    }

    public function test_labels_are_created_polled_and_downloaded_in_one_batch(): void
    {
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/logistics/create_shipping_document', ['response' => ['result_list' => [
            ['order_sn' => 'SN1'], ['order_sn' => 'SN2'], ['order_sn' => 'SN3', 'fail_error' => 'logistics.not_ready', 'fail_message' => 'Belum diatur kirim'],
        ]]]);
        $this->shopee('/api/v2/logistics/get_shipping_document_result',
            ['response' => ['result_list' => [['order_sn' => 'SN1', 'status' => 'READY'], ['order_sn' => 'SN2', 'status' => 'PROCESSING']]]],
            ['response' => ['result_list' => [['order_sn' => 'SN2', 'status' => 'READY']]]],
        );
        $this->shopee('/api/v2/logistics/download_shipping_document', Http::response('%PDF-1.4 label', 200, ['Content-Type' => 'application/pdf']));

        $result = $this->logistics->labels($account, [['order_sn' => 'SN1'], ['order_sn' => 'SN2', 'package_number' => 'PKG-2'], ['order_sn' => 'SN3'], ['order_sn' => 'SN1']]);

        $this->assertSame(['%PDF-1.4 label'], $result['pdfs']);
        $this->assertSame(['SN1', 'SN2'], $result['ready']);
        $this->assertSame([], $result['pending']);
        $this->assertSame(['SN3' => 'Belum diatur kirim'], $result['failed']);

        $create = $this->shopeeCalls('/api/v2/logistics/create_shipping_document')[0]->data();
        $this->assertCount(3, $create['order_list'], 'pesanan ganda dikirim sekali');
        $this->assertSame(['order_sn' => 'SN2', 'package_number' => 'PKG-2', 'shipping_document_type' => 'THERMAL_AIR_WAYBILL'], $create['order_list'][1]);
        $this->assertCount(1, $this->shopeeCalls('/api/v2/logistics/create_shipping_document'));
        $this->assertCount(2, $this->shopeeCalls('/api/v2/logistics/get_shipping_document_result'));
        $this->assertCount(1, $this->shopeeCalls('/api/v2/logistics/download_shipping_document'));
        $this->assertCount(2, $this->shopeeCalls('/api/v2/logistics/download_shipping_document')[0]->data()['order_list']);
    }

    public function test_bulk_labels_need_one_detail_call_and_one_document_for_many_orders(): void
    {
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/order/get_order_detail', ['response' => ['order_list' => [$this->orderDetail('SN1'), $this->orderDetail('SN2')]]]);
        $this->shopee('/api/v2/logistics/create_shipping_document', ['response' => ['result_list' => [['order_sn' => 'SN1'], ['order_sn' => 'SN2']]]]);
        $this->shopee('/api/v2/logistics/get_shipping_document_result', ['response' => ['result_list' => [
            ['order_sn' => 'SN1', 'status' => 'READY'], ['order_sn' => 'SN2', 'status' => 'READY'],
        ]]]);
        $this->shopee('/api/v2/logistics/download_shipping_document', Http::response('%PDF-1.4 dua label', 200, ['Content-Type' => 'application/pdf']));

        $batch = app(ShopeeDriver::class)->shippingLabels($account, ['SN1', 'SN2', 'SN-HILANG']);

        $this->assertSame([['orders' => ['SN1', 'SN2'], 'pdf' => '%PDF-1.4 dua label']], $batch->files);
        $this->assertSame(['SN-HILANG'], array_keys($batch->failed));
        $this->assertSame([], $batch->pending);
        $this->assertCount(1, $this->shopeeCalls('/api/v2/order/get_order_detail'));
        $this->assertCount(1, $this->shopeeCalls('/api/v2/logistics/download_shipping_document'));
    }

    public function test_label_polling_is_bounded_and_unfinished_orders_come_back_as_pending(): void
    {
        config(['shopee.document_poll_attempts' => 3]);
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/logistics/create_shipping_document', ['response' => ['result_list' => [['order_sn' => 'SN1']]]]);
        $this->shopee('/api/v2/logistics/get_shipping_document_result', ['response' => ['result_list' => [['order_sn' => 'SN1', 'status' => 'PROCESSING']]]]);

        $result = $this->logistics->labels($account, [['order_sn' => 'SN1']]);

        $this->assertSame(['SN1'], $result['pending']);
        $this->assertSame([], $result['pdfs']);
        $this->assertCount(3, $this->shopeeCalls('/api/v2/logistics/get_shipping_document_result'));
        $this->assertCount(0, $this->shopeeCalls('/api/v2/logistics/download_shipping_document'));
        Sleep::assertSleptTimes(2);
    }

    public function test_more_than_fifty_labels_are_split_into_batches(): void
    {
        $account = $this->shopeeAccount();
        $ready = fn (Request $r) => ['response' => ['result_list' => array_map(fn ($o) => ['order_sn' => $o['order_sn'], 'status' => 'READY'], $r['order_list'])]];
        $this->shopee('/api/v2/logistics/create_shipping_document', ['response' => ['result_list' => []]]);
        $this->shopee('/api/v2/logistics/get_shipping_document_result', $ready);
        $this->shopee('/api/v2/logistics/download_shipping_document', Http::response('%PDF', 200, ['Content-Type' => 'application/pdf']));

        $result = $this->logistics->labels($account, array_map(fn ($i) => ['order_sn' => 'SN'.$i], range(1, 60)));

        $this->assertCount(60, $result['ready']);
        $this->assertCount(2, $result['pdfs']);
        $this->assertCount(2, $this->shopeeCalls('/api/v2/logistics/create_shipping_document'));
    }

    public function test_a_refused_download_marks_the_batch_failed(): void
    {
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/logistics/create_shipping_document', ['response' => ['result_list' => [['order_sn' => 'SN1']]]]);
        $this->shopee('/api/v2/logistics/get_shipping_document_result', ['response' => ['result_list' => [['order_sn' => 'SN1', 'status' => 'READY']]]]);
        $this->shopee('/api/v2/logistics/download_shipping_document', ['error' => 'logistics.document_expired', 'message' => 'expired']);

        $result = $this->logistics->labels($account, [['order_sn' => 'SN1']]);

        $this->assertSame([], $result['ready']);
        $this->assertArrayHasKey('SN1', $result['failed']);
    }

    // ------------------------------------------------------------------ retur

    public function test_returns_are_listed_in_windows_of_at_most_fifteen_days_and_mapped(): void
    {
        $this->freezeSecond();
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/returns/get_return_list', ['response' => ['more' => true, 'return' => [[
            'return_sn' => 'R1', 'order_sn' => 'SN1', 'status' => 'ACCEPTED', 'reason' => 'ITEM_DAMAGED',
            'needs_logistics' => true, 'tracking_number' => 'RET123', 'refund_amount' => 25000.5,
            'create_time' => now()->subDay()->getTimestamp(), 'update_time' => now()->getTimestamp(),
            'item' => [['item_id' => 9001, 'model_id' => 55, 'variation_sku' => 'SKU-B', 'amount' => 2]],
        ]]]]);

        $page = app(ShopeeReturns::class)->page($account, now()->subDays(40), now());

        $query = $this->query($this->shopeeCalls('/api/v2/returns/get_return_list')[0]);
        $this->assertSame(15 * 86400, (int) $query['create_time_to'] - (int) $query['create_time_from']);
        $this->assertTrue($page['more']);

        $return = $page['returns'][0];
        $this->assertSame('R1', $return->returnSn);
        $this->assertSame('damaged', $return->reason);
        $this->assertSame('25000.50', $return->refundAmount);
        $this->assertTrue($return->isFinal());
        $this->assertTrue($return->expectsGoodsBack());
        $this->assertSame([['external_product_id' => '9001', 'external_variant_id' => '55', 'external_sku' => 'SKU-B', 'quantity' => 2]], $return->items);
    }

    public function test_a_single_return_detail_and_refund_only_returns(): void
    {
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/returns/get_return_detail', ['response' => [
            'return_sn' => 'R2', 'order_sn' => 'SN2', 'status' => 'REQUESTED', 'reason' => 'SOMETHING_NEW', 'needs_logistics' => false, 'item' => [],
        ]]);

        $return = app(ShopeeReturns::class)->detail($account, 'R2');

        $this->assertSame('other', $return->reason);
        $this->assertFalse($return->isFinal());
        $this->assertFalse($return->expectsGoodsBack());
        $this->assertSame('R2', $this->query($this->shopeeCalls('/api/v2/returns/get_return_detail')[0])['return_sn']);
    }
}
