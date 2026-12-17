<?php

namespace Tests\Feature\Channels\Studio;

use App\Channels\ChannelOrderIngestor;
use App\Channels\Data\ChannelOrderData;
use App\Channels\Data\ChannelOrderItemData;
use App\Channels\Data\PayoutLine;
use App\Jobs\Channels\PullChannelPayouts;
use App\Models\ChannelAccount;
use App\Models\ChannelOrder;
use App\Models\ChannelPayout;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Channels\InteractsWithChannels;
use Tests\TestCase;

/** Rekonsiliasi dana: tarik dana cair, keadaan per pesanan, tanda diperiksa. */
class SettlementReconciliationTest extends TestCase
{
    use InteractsWithChannels;
    use RefreshDatabase;

    private User $admin;

    private ChannelAccount $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeChannel();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $this->shop = $this->account('SHOP-A', ['name' => 'Toko Alfa']);
        $this->product('KAOS', 50);
    }

    private function order(string $id, string $status, ?string $settlement, int $daysAgo = 3): ChannelOrder
    {
        $order = app(ChannelOrderIngestor::class)->ingest($this->shop, new ChannelOrderData(
            externalOrderId: $id, status: $status,
            items: [new ChannelOrderItemData(1, 'P-1', '', 'KAOS', 'Kaos', '100000')],
            totalAmount: '100000', orderedAt: now()->subDays($daysAgo), updatedAt: now()->subDays($daysAgo),
        ));
        $order->forceFill(['settlement_amount' => $settlement, 'external_updated_at' => now()->subDays($daysAgo)])->save();

        return $order;
    }

    public function test_payouts_are_pulled_and_orders_are_classified(): void
    {
        $matched = $this->order('OK-1', 'completed', '90000.00');
        $diff = $this->order('DIFF-1', 'completed', '90000.00');
        $late = $this->order('LATE-1', 'completed', '88000.00', 20);
        $waiting = $this->order('WAIT-1', 'shipped', null);
        $cancelled = $this->order('BATAL-1', 'cancelled', null);
        $this->order('BARU-1', 'to_ship', null);

        $this->fake->payouts['SHOP-A'] = [
            new PayoutLine('OK-1', '90000.00', now()->subDay(), 'escrow'),
            new PayoutLine('DIFF-1', '85000.00', now()->subDay(), 'escrow'),
            new PayoutLine('BATAL-1', '15000.00', now()->subDay(), 'escrow'),
            new PayoutLine('BELUM-ADA', '5000.00', now()->subDay(), 'escrow'),
        ];

        PullChannelPayouts::dispatch(1, $this->shop->id, 'manual');

        $this->assertSame('90000.00', $matched->refresh()->payout_amount);
        $this->assertSame(1, ChannelPayout::query()->whereNull('channel_order_id')->count());
        $this->assertNotNull($this->shop->refresh()->setting(PullChannelPayouts::CURSOR_KEY));

        $response = $this->actingAs($this->admin)->withHeader('X-Paketpas-Client', 'next')
            ->get(route('admin.channels.settlements.index'))
            ->assertOk()
            ->assertJsonPath('data.summary.states.matched.count', 1)
            ->assertJsonPath('data.summary.states.difference.count', 1)
            ->assertJsonPath('data.summary.states.late.count', 1)
            ->assertJsonPath('data.summary.states.waiting.count', 1)
            ->assertJsonPath('data.summary.states.unexpected.count', 1)
            ->assertJsonPath('data.summary.totals.problems', 3)
            ->assertJsonPath('data.orphans', 1);

        $this->assertEquals(-5000, $response->json('data.summary.totals.difference'));
        $this->assertEquals(88000 + 100000, $response->json('data.summary.totals.unpaid'));
        $this->assertCount(5, $response->json('data.orders.data'), 'pesanan belum dikirim tidak ikut');

        $this->actingAs($this->admin)->withHeader('X-Paketpas-Client', 'next')
            ->get(route('admin.channels.settlements.index', ['state' => 'problems']))
            ->assertOk()->assertJsonCount(3, 'data.orders.data');

        // Tanda diperiksa.
        $this->flushHeaders();
        $this->actingAs($this->admin)->put(route('admin.channels.settlements.resolve', $diff), ['resolved' => true, 'note' => 'potongan iklan'])
            ->assertSessionHasNoErrors();
        $this->assertSame('potongan iklan', $diff->refresh()->recon_note);

        $this->actingAs($this->admin)->withHeader('X-Paketpas-Client', 'next')
            ->get(route('admin.channels.settlements.index'))
            ->assertJsonPath('data.summary.states.difference.count', 0)
            ->assertJsonPath('data.summary.states.resolved.count', 1);

        $this->flushHeaders();
        $this->actingAs($this->admin)->get(route('admin.channels.settlements.export'))->assertOk();

        // Pesanan yang masuk belakangan dipasangkan pada tarikan berikutnya.
        $this->order('BELUM-ADA', 'completed', '5000.00');
        PullChannelPayouts::dispatch(1, $this->shop->id, 'manual');
        $this->assertSame(0, ChannelPayout::query()->whereNull('channel_order_id')->count());
        $this->assertSame('5000.00', ChannelOrder::where('external_order_id', 'BELUM-ADA')->value('payout_amount'));

        unset($waiting, $late, $cancelled);
    }

    public function test_permissions(): void
    {
        $staff = User::factory()->create(['role_id' => Role::where('slug', 'staff-gudang')->value('id')]);
        $order = $this->order('OK-1', 'completed', '90000.00');

        $this->actingAs($staff)->get(route('admin.channels.settlements.index'))->assertForbidden();
        $this->actingAs($staff)->put(route('admin.channels.settlements.resolve', $order), ['resolved' => true])->assertForbidden();
        $this->actingAs($this->admin)->post(route('admin.channels.settlements.pull'))->assertSessionHasNoErrors();
    }
}
