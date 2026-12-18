<?php

namespace Tests\Feature\Channels\Profit;

use App\Channels\ChannelOrderIngestor;
use App\Channels\Data\ChannelOrderData;
use App\Channels\Data\ChannelOrderItemData;
use App\Models\ChannelAccount;
use App\Models\ChannelOrder;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Feature\Channels\InteractsWithChannels;
use Tests\TestCase;

/**
 * Halaman Laba per Pesanan: izin, HPP & laba tersembunyi tanpa izin HPP,
 * isian manual, dan isolasi antar klien.
 */
class ProfitPagesTest extends TestCase
{
    use InteractsWithChannels;
    use RefreshDatabase;

    private User $admin;

    private User $staff;

    private User $viewer;

    private ChannelOrder $order;

    private Tenant $tenantB;

    private ChannelOrder $orderB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeChannel();
        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $this->staff = User::factory()->create(['role_id' => Role::where('slug', 'staff-gudang')->value('id')]);
        // Boleh melihat toko, tetapi tidak boleh melihat HPP.
        $viewer = Role::create(['name' => 'Admin Toko', 'slug' => 'admin-toko', 'is_super_admin' => false]);
        $viewer->permissions()->sync(Permission::whereIn('slug', ['channels.view', 'fields.selling_price'])->pluck('id'));
        $this->viewer = User::factory()->create(['role_id' => $viewer->id]);

        $shop = $this->account('SHOP-A', ['name' => 'Toko Alfa']);
        $this->product('KAOS', 10, ['cost' => 43210]);
        $this->order = $this->ingestInto($shop, 'PESANAN-A', 'KAOS', '100000.00');

        $this->tenantB = $this->makeTenant('klien-b');
        $this->orderB = $this->as($this->tenantB, function () {
            $shop = $this->account('SHOP-B', ['name' => 'Toko Beta']);
            $this->product('KAOS', 10, ['cost' => 77777]);

            return $this->ingestInto($shop, 'PESANAN-B', 'KAOS', '200000.00');
        });

        app(TenantContext::class)->setFallback(null);
    }

    private function ingestInto(ChannelAccount $shop, string $id, string $sku, string $price): ChannelOrder
    {
        return app(ChannelOrderIngestor::class)->ingest($shop, new ChannelOrderData(
            externalOrderId: $id, status: 'completed',
            items: [new ChannelOrderItemData(1, 'P-1', '', $sku, 'Kaos', $price)],
            orderedAt: now()->subDay(), updatedAt: now(),
        ));
    }

    public function test_the_page_needs_channel_permission(): void
    {
        $this->actingAs($this->staff)->get(route('admin.channels.profit.index'))->assertForbidden();
        $this->actingAs($this->staff)->get(route('admin.channels.profit.show', $this->order))->assertForbidden();
    }

    public function test_cost_and_profit_show_only_with_the_cost_permission(): void
    {
        $this->actingAs($this->admin)->get(route('admin.channels.profit.index'))
            ->assertOk()->assertSee('PESANAN-A')->assertSee('43210')
            ->assertDontSee('PESANAN-B')->assertDontSee('77.777');

        $this->actingAs($this->viewer)->get(route('admin.channels.profit.index'))
            ->assertOk()->assertSee('PESANAN-A')->assertSee('100000')
            ->assertDontSee('43.210')->assertDontSee('56.790')->assertDontSee('data-profit-total', false);

        $this->actingAs($this->viewer)->get(route('admin.channels.profit.show', $this->order))
            ->assertOk()->assertDontSee('43.210')->assertDontSee('data-profit-cost', false)->assertDontSee('data-profit-value', false)
            ->assertDontSee('name="manual_fee_amount"', false);
    }

    public function test_manual_costs_are_saved_with_who_and_when(): void
    {
        $this->actingAs($this->viewer)->put(route('admin.channels.profit.update', $this->order), ['manual_fee_amount' => 5000])->assertForbidden();

        $this->actingAs($this->admin)->put(route('admin.channels.profit.update', $this->order), [
            'manual_fee_amount' => 8000, 'manual_shipping_cost' => 2000, 'manual_note' => 'dari laporan dana',
        ])->assertRedirect(route('admin.channels.profit.show', $this->order));

        $order = $this->as(1, fn () => $this->order->refresh());
        $this->assertSame(['8000.00', '2000.00', $this->admin->id], [$order->manual_fee_amount, $order->manual_shipping_cost, $order->manual_updated_by]);
        $this->assertNotNull($order->manual_updated_at);

        // 100.000 − 8.000 − 2.000 − 43.210 = 46.790
        $this->actingAs($this->admin)->get(route('admin.channels.profit.show', $this->order))->assertOk()->assertSee('46790')->assertSee('Isian manual');

        $this->actingAs($this->admin)->put(route('admin.channels.profit.update', $this->order), ['manual_fee_amount' => -1])->assertSessionHasErrors('manual_fee_amount');
    }

    public function test_other_tenants_orders_are_not_reachable(): void
    {
        $this->actingAs($this->admin)->get(route('admin.channels.profit.show', $this->orderB))->assertNotFound();
        $this->actingAs($this->admin)->put(route('admin.channels.profit.update', $this->orderB), ['manual_fee_amount' => 1])->assertNotFound();

        $this->assertNull($this->as($this->tenantB, fn () => $this->orderB->refresh()->manual_fee_amount));
    }

    public function test_loss_filter_sku_summary_and_excel_respect_the_cost_permission(): void
    {
        // PESANAN-A: 100.000 − 70.000 (potongan manual) − 43.210 = −13.210 (rugi).
        $this->actingAs($this->admin)->put(route('admin.channels.profit.update', $this->order), ['manual_fee_amount' => 70000, 'manual_voucher_amount' => 0]);

        $this->actingAs($this->admin)->getJson(route('admin.channels.profit.index', ['laba' => 'rugi']), ['X-Paketpas-Client' => 'next'])
            ->assertOk()->assertJsonPath('data.total.loss_orders', 1)->assertJsonPath('data.lossSkuCount', 1)
            ->assertJsonPath('data.orders.meta.total', 1)->assertJsonPath('data.bySku.0.sku', 'KAOS')->assertJsonPath('data.bySku.0.profit', -13210);
        $this->actingAs($this->admin)->getJson(route('admin.channels.profit.index', ['laba' => 'untung']), ['X-Paketpas-Client' => 'next'])
            ->assertOk()->assertJsonPath('data.orders.meta.total', 0);

        // Tanpa izin HPP: saringan laba diabaikan dan laba per SKU tidak dikirim.
        $json = $this->actingAs($this->viewer)->getJson(route('admin.channels.profit.index', ['laba' => 'untung']), ['X-Paketpas-Client' => 'next'])
            ->assertOk()->assertJsonPath('data.orders.meta.total', 1)->assertJsonPath('data.bySku.0.sku', 'KAOS')->json();
        $this->assertArrayNotHasKey('profit', $json['data']['bySku'][0]);
        $this->assertArrayNotHasKey('loss_orders', $json['data']['total']);
        $this->assertNull($json['data']['lossSkuCount']);

        $admin = $this->actingAs($this->admin)->get(route('admin.channels.profit.export'))->assertOk();
        $this->assertSheet($admin, 'Per SKU', ['SKU', 'Laba (Rp)', 'HPP (Rp)'], ['KAOS', -13210]);

        $viewer = $this->actingAs($this->viewer)->get(route('admin.channels.profit.export'))->assertOk();
        $this->assertSheet($viewer, 'Per Pesanan', ['Pesanan', 'Penjualan (Rp)'], ['PESANAN-A'], ['HPP (Rp)', 'Laba (Rp)', 'Potongan (Rp)']);
        $this->assertStringNotContainsString('PESANAN-B', $this->sheetText($viewer, 'Per Pesanan'));
    }

    /** @param  array<int, string>  $absent */
    private function assertSheet($response, string $sheet, array $headers, array $values, array $absent = []): void
    {
        $text = $this->sheetText($response, $sheet);
        foreach ([...$headers, ...$values] as $needle) {
            $this->assertStringContainsString((string) $needle, $text);
        }
        foreach ($absent as $needle) {
            $this->assertStringNotContainsString($needle, $text);
        }
    }

    private function sheetText($response, string $sheet): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, $response->streamedContent());
        $rows = IOFactory::load($path)->getSheetByName($sheet)->toArray(null, true, false);
        unlink($path);

        return json_encode($rows);
    }
}
