<?php

namespace Tests\Feature\Channels\TiktokShop;

use App\Channels\TiktokShop\TiktokShopDriver;
use App\Channels\TiktokShop\TiktokShopLogistics;
use App\Channels\TiktokShop\TiktokShopReturns;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Channels\InteractsWithChannels;
use Tests\TestCase;

/** Kirim barang, resi, label, dan pemetaan retur TikTok Shop. */
class TiktokShopLogisticsTest extends TestCase
{
    use InteractsWithChannels;
    use InteractsWithTiktokShop;
    use RefreshDatabase;

    private TiktokShopLogistics $logistics;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTiktokShop();
        $this->logistics = new TiktokShopLogistics(app(TiktokShopDriver::class));
    }

    public function test_the_package_of_an_order_is_found_from_the_order(): void
    {
        $account = $this->tiktokAccount();
        $this->tiktok('/order/orders', ['orders' => [$this->tiktokOrder('A1')]]);

        $this->assertSame('PKG-A1', $this->logistics->packageId($account, 'A1'));
    }

    public function test_shipping_options_list_handover_methods_and_available_pickup_slots(): void
    {
        $account = $this->tiktokAccount();
        $this->tiktok('/fulfillment/packages/PKG-1/handover_time_slots', [
            'can_pickup' => true, 'can_drop_off' => true,
            'pickup_slots' => [
                ['start_time' => 1700000000, 'end_time' => 1700007200, 'avaliable' => true],
                ['start_time' => 1700100000, 'end_time' => 1700107200, 'avaliable' => false],
            ],
        ]);

        $options = $this->logistics->shippingOptions($account, 'PKG-1');

        $this->assertSame(['pickup', 'dropoff'], $options['methods']);
        $this->assertSame([['start_time' => 1700000000, 'end_time' => 1700007200]], $options['pickup_slots']);
    }

    public function test_ship_sends_the_chosen_method_and_slot(): void
    {
        $account = $this->tiktokAccount();
        $this->tiktok('/fulfillment/packages/PKG-1/ship', []);

        $this->logistics->shipPackage($account, 'PKG-1', 'pickup', ['start_time' => 1, 'end_time' => 2]);
        $this->logistics->shipPackage($account, 'PKG-1', 'dropoff');

        $calls = $this->tiktokCalls('/fulfillment/packages/PKG-1/ship');
        $this->assertSame(['handover_method' => 'PICKUP', 'pickup_slot' => ['start_time' => 1, 'end_time' => 2]], $calls[0]->data());
        $this->assertSame(['handover_method' => 'DROP_OFF'], $calls[1]->data());
    }

    public function test_an_unknown_method_or_a_pickup_without_slot_is_refused_locally(): void
    {
        $account = $this->tiktokAccount();

        foreach ([['kurir', null], ['pickup', null]] as [$method, $slot]) {
            try {
                $this->logistics->shipPackage($account, 'PKG-1', $method, $slot);
                $this->fail('Harus ditolak');
            } catch (\InvalidArgumentException) {
            }
        }

        $this->assertSame([], $this->tiktokCalls());
    }

    public function test_tracking_number_of_a_package(): void
    {
        $account = $this->tiktokAccount();
        $this->tiktok('/fulfillment/packages/PKG-1', ['tracking_number' => 'JX999']);

        $this->assertSame('JX999', $this->logistics->trackingNumber($account, 'PKG-1'));
    }

    public function test_labels_are_downloaded_only_from_tiktok_hosts_without_the_token(): void
    {
        $account = $this->tiktokAccount();
        $this->tiktok('/fulfillment/packages/PKG-1/shipping_documents', ['doc_url' => 'https://p16-oec.ibyteimg.com/label/1.pdf?x=1']);
        $this->tiktok('/fulfillment/packages/PKG-2/shipping_documents', ['doc_url' => 'https://penyerang.test/label.pdf']);
        $this->tiktok('/fulfillment/packages/PKG-3/shipping_documents', ['doc_url' => 'http://p16-oec.ibyteimg.com/label/3.pdf']);
        $this->tiktok('/fulfillment/packages/PKG-4/shipping_documents', ['doc_url' => '']);
        $this->tiktok('p16-oec.ibyteimg.com/label/1.pdf', Http::response('%PDF-1.4 label', 200));

        $result = $this->logistics->labels($account, ['PKG-1', 'PKG-2', 'PKG-3', 'PKG-4']);

        $this->assertSame(['PKG-1'], $result['ready']);
        $this->assertSame('%PDF-1.4 label', $result['pdfs']['PKG-1']);
        $this->assertSame(['PKG-2', 'PKG-3'], array_keys($result['failed']));
        $this->assertSame(['PKG-4'], $result['pending']);

        $download = $this->tiktokCalls('p16-oec.ibyteimg.com/label/1.pdf')[0];
        $this->assertSame([], $download->header('x-tts-access-token'));
        $this->assertSame([], $this->tiktokCalls('penyerang.test/label.pdf'));
        $this->assertSame('A6', $this->query($this->tiktokCalls('/fulfillment/packages/PKG-1/shipping_documents')[0])['document_size']);
    }

    public function test_bulk_labels_find_packages_in_one_call_and_fetch_documents_in_parallel(): void
    {
        $account = $this->tiktokAccount();
        $this->tiktok('/order/orders', ['orders' => [$this->tiktokOrder('A1'), $this->tiktokOrder('A2'), $this->tiktokOrder('A3')]]);
        $this->tiktok('/fulfillment/packages/PKG-A1/shipping_documents', ['doc_url' => 'https://sf16.tiktokcdn.com/a1.pdf']);
        $this->tiktok('/fulfillment/packages/PKG-A2/shipping_documents', ['code' => 21011001, 'message' => 'Package status not allowed']);
        $this->tiktok('/fulfillment/packages/PKG-A3/shipping_documents', ['doc_url' => '']);
        $this->tiktok('sf16.tiktokcdn.com/a1.pdf', Http::response('%PDF-1.4 a1', 200));

        $batch = app(TiktokShopDriver::class)->shippingLabels($account, ['A1', 'A2', 'A3', 'A-HILANG']);

        $this->assertSame([['orders' => ['A1'], 'pdf' => '%PDF-1.4 a1']], $batch->files);
        $this->assertSame(['A3'], $batch->pending);
        $this->assertSame(['A-HILANG', 'A2'], collect($batch->failed)->keys()->sort()->values()->all());
        $this->assertCount(1, $this->tiktokCalls('/order/orders'), 'nomor paket dicari sekali untuk semua pesanan');
    }

    public function test_bulk_labels_stop_calling_when_the_shop_call_cap_runs_out(): void
    {
        config(['tiktok_shop.calls_per_minute' => 2]);
        $account = $this->tiktokAccount();
        $this->tiktok('/fulfillment/packages/PKG-1/shipping_documents', ['doc_url' => 'https://sf16.tiktokcdn.com/1.pdf']);
        $this->tiktok('/fulfillment/packages/PKG-2/shipping_documents', ['doc_url' => 'https://sf16.tiktokcdn.com/2.pdf']);
        $this->tiktok('sf16.tiktokcdn.com/1.pdf', Http::response('%PDF-1', 200));
        $this->tiktok('sf16.tiktokcdn.com/2.pdf', Http::response('%PDF-2', 200));

        $result = $this->logistics->labels($account, ['PKG-1', 'PKG-2', 'PKG-3', 'PKG-4']);

        $this->assertSame(['PKG-1', 'PKG-2'], $result['ready']);
        $this->assertSame(['PKG-3', 'PKG-4'], $result['pending']);
        $this->assertSame([], $this->tiktokCalls('/fulfillment/packages/PKG-3/shipping_documents'));
    }

    public function test_a_download_that_is_not_a_pdf_fails_that_package(): void
    {
        $account = $this->tiktokAccount();
        $this->tiktok('/fulfillment/packages/PKG-1/shipping_documents', ['doc_url' => 'https://sf16.tiktokcdn.com/label.pdf']);
        $this->tiktok('sf16.tiktokcdn.com/label.pdf', Http::response('<html>login</html>', 200));

        $result = $this->logistics->labels($account, ['PKG-1']);

        $this->assertSame([], $result['ready']);
        $this->assertArrayHasKey('PKG-1', $result['failed']);
    }

    public function test_when_the_shop_call_cap_runs_out_the_rest_come_back_as_pending(): void
    {
        config(['tiktok_shop.calls_per_minute' => 1]);
        $account = $this->tiktokAccount();
        $this->tiktok('/fulfillment/packages/PKG-1/shipping_documents', ['doc_url' => 'https://sf16.tiktokcdn.com/1.pdf']);
        $this->tiktok('sf16.tiktokcdn.com/1.pdf', Http::response('%PDF-1', 200));

        $result = $this->logistics->labels($account, ['PKG-1', 'PKG-2', 'PKG-3']);

        $this->assertSame(['PKG-1'], $result['ready']);
        $this->assertSame(['PKG-2', 'PKG-3'], $result['pending']);
        $this->assertCount(1, $this->tiktokCalls('/fulfillment/packages/PKG-1/shipping_documents'));
    }

    public function test_returns_are_listed_by_update_time_with_page_tokens_and_mapped(): void
    {
        $this->freezeSecond();
        $account = $this->tiktokAccount();
        $this->tiktok('/return_refund/returns/search', ['next_page_token' => 'r2', 'return_orders' => [$this->tiktokReturn('R1')]]);

        $page = app(TiktokShopDriver::class)->fetchReturns($account, now()->subDays(40), now());

        $call = $this->tiktokCalls('/return_refund/returns/search')[0];
        $this->assertSame(15 * 86400, $call->data()['update_time_lt'] - $call->data()['update_time_ge']);
        $this->assertSame('r2', $page['next']);

        $return = $page['returns'][0];
        $this->assertSame('R1', $return->returnSn);
        $this->assertSame('ORD-R1', $return->orderSn);
        $this->assertSame('damaged', $return->reason);
        $this->assertSame('RTR-R1', $return->trackingNumber);
        $this->assertSame('25000.00', $return->refundAmount);
        $this->assertTrue($return->expectsGoodsBack());
        $this->assertFalse($return->isFinal());
        $this->assertSame([['external_product_id' => '', 'external_variant_id' => 'SKU-ID-55', 'external_sku' => 'KAOS-HITAM', 'quantity' => 2]], $return->items);

        app(TiktokShopDriver::class)->fetchReturns($account, now()->subDay(), now(), 'r2');
        $this->assertSame('r2', $this->query($this->tiktokCalls('/return_refund/returns/search')[1])['page_token']);
    }

    public function test_refund_only_and_cancelled_returns_bring_no_goods_back(): void
    {
        $refund = TiktokShopReturns::toReturn($this->tiktokReturn('R2', ['return_type' => 'REFUND', 'return_status' => 'RETURN_OR_REFUND_REQUEST_SUCCESS']));
        $cancelled = TiktokShopReturns::toReturn($this->tiktokReturn('R3', ['return_status' => 'RETURN_OR_REFUND_REQUEST_CANCEL']));

        $this->assertFalse($refund->expectsGoodsBack());
        $this->assertTrue($refund->isFinal());
        $this->assertFalse($cancelled->expectsGoodsBack());
        $this->assertTrue($cancelled->isFinal());
    }

    public function test_free_text_reasons_are_mapped_by_keyword(): void
    {
        $this->assertSame('wrong_size', TiktokShopReturns::reason(['return_reason_text' => 'Ukuran tidak cocok']));
        $this->assertSame('wrong_item', TiktokShopReturns::reason(['return_reason' => 'seller_sent_wrong_item']));
        $this->assertSame('missing', TiktokShopReturns::reason(['return_reason_text' => 'Barang kurang 1']));
        $this->assertSame('other', TiktokShopReturns::reason([]));
    }
}
