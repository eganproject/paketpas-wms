<?php

namespace Tests\Feature\Channels\Profit;

use App\Channels\Shopee\ShopeeDriver;
use App\Channels\TiktokShop\TiktokShopDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Channels\Shopee\InteractsWithShopee;
use Tests\Feature\Channels\TiktokShop\InteractsWithTiktokShop;
use Tests\TestCase;

/** Rincian dana pesanan Shopee & TikTok Shop. HTTP palsu saja. */
class MarketplaceFinanceTest extends TestCase
{
    use InteractsWithShopee, InteractsWithTiktokShop {
        InteractsWithShopee::query insteadof InteractsWithTiktokShop;
    }
    use RefreshDatabase;

    public function test_shopee_escrow_detail_is_mapped_to_fees_shipping_and_settlement(): void
    {
        $this->setUpShopee();
        $account = $this->shopeeAccount();
        $this->shopee('/api/v2/payment/get_escrow_detail', ['response' => ['order_sn' => 'SN1', 'order_income' => [
            'escrow_amount' => 87650.5,
            'commission_fee' => 6000,
            'service_fee' => 3000,
            'seller_transaction_fee' => 1500,
            'order_ams_commission_fee' => 0,
            'final_shipping_fee' => -1850,
            'voucher_from_seller' => 0,
        ]]]);

        $finance = app(ShopeeDriver::class)->fetchOrderFinance($account, 'SN1');

        $this->assertSame(['10500.00', '1850.00', '87650.50'], [$finance->feeAmount, $finance->shippingCost, $finance->settlementAmount]);
        $this->assertSame('-1850.00', $finance->breakdown['final_shipping_fee']);
        $this->assertSame('SN1', $this->query($this->shopeeCalls('/api/v2/payment/get_escrow_detail')[0])['order_sn']);
    }

    public function test_shopee_without_income_yet_returns_nothing(): void
    {
        $this->setUpShopee();
        $this->shopee('/api/v2/payment/get_escrow_detail', ['response' => ['order_sn' => 'SN1']]);

        $this->assertNull(app(ShopeeDriver::class)->fetchOrderFinance($this->shopeeAccount(), 'SN1'));
    }

    public function test_tiktok_statement_transactions_are_mapped_with_positive_costs(): void
    {
        $this->setUpTiktokShop();
        $account = $this->tiktokAccount();
        $this->tiktok('/finance/orders/5770001/statement_transactions', ['statement_transactions' => [
            [
                'settlement_amount' => '90000',
                'fee_and_tax_amount' => '-7500',
                'shipping_cost_amount' => '-2500',
                'fee_tax_breakdown' => ['fee' => ['platform_commission_amount' => '-5000', 'transaction_fee_amount' => '-2500']],
            ],
        ]]);

        $finance = app(TiktokShopDriver::class)->fetchOrderFinance($account, '5770001');

        $this->assertSame(['7500.00', '2500.00', '90000.00'], [$finance->feeAmount, $finance->shippingCost, $finance->settlementAmount]);
        $this->assertSame('-5000.00', $finance->breakdown['platform_commission_amount']);
        $this->assertStringContainsString('/finance/202309/orders/5770001/statement_transactions', $this->tiktokCalls()[0]->url());
    }

    public function test_tiktok_without_transactions_returns_nothing(): void
    {
        $this->setUpTiktokShop();
        $this->tiktok('/finance/orders/5770001/statement_transactions', ['statement_transactions' => []]);

        $this->assertNull(app(TiktokShopDriver::class)->fetchOrderFinance($this->tiktokAccount(), '5770001'));
    }
}
