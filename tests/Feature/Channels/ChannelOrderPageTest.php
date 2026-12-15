<?php

namespace Tests\Feature\Channels;

use App\Channels\Data\ChannelOrderData;
use App\Channels\Data\ChannelOrderItemData;
use App\Channels\ChannelOrderIngestor;
use App\Models\Role;
use App\Models\ShipmentImport;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pesanan yang ditarik dari toko Shopee/TikTok tampil di menu Pesanan
 * (tab Dari Toko), hanya-baca, dengan tanda apakah resinya sudah ada di
 * data resi gudang.
 */
class ChannelOrderPageTest extends TestCase
{
    use InteractsWithChannels;
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeChannel();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
    }

    public function test_the_orders_menu_lists_orders_from_the_shops(): void
    {
        $account = $this->account('SHOP-A');
        $this->ingest($account, 'ORDER-DI-GUDANG', 'SPXID111');
        $this->ingest($account, 'ORDER-BELUM', 'SPXID222');

        // Resi pertama sudah diunggah lewat Import Resi.
        $import = ShipmentImport::create(['filename' => 'resi.csv', 'source' => 'ginee', 'row_count' => 1, 'detected_columns' => ['tracking_number']]);
        $order = $import->orders()->create(['tracking_number' => 'SPXID111', 'marketplace' => 'Shopee', 'order_date' => now()]);

        $html = $this->actingAs($this->admin)->get(route('admin.channels.orders.index'))
            ->assertOk()
            ->assertSee('ORDER-DI-GUDANG')
            ->assertSee('ORDER-BELUM')
            ->assertSee('Toko SHOP-A')
            ->assertSee('data-page-tabs', false)
            ->getContent();

        $this->assertStringContainsString(route('admin.orders.index', ['search' => 'SPXID111']), html_entity_decode($html));
        $this->assertSame(1, substr_count($html, "Ada di data resi</a>"));
        $this->assertSame(2, substr_count($html, "Belum ada di data resi"), "Satu di catatan, satu di pesanan yang belum diunggah.");

        // Nominal uang tidak ditampilkan di halaman ini.
        $this->assertStringNotContainsString('12.345', $html);

        // Saringan pencarian.
        $this->actingAs($this->admin)->get(route('admin.channels.orders.index', ['search' => 'SPXID222']))
            ->assertOk()
            ->assertSee('ORDER-BELUM')
            ->assertDontSee('ORDER-DI-GUDANG');
    }

    public function test_the_tab_sits_next_to_the_order_list(): void
    {
        $this->actingAs($this->admin)->get(route('admin.orders.index'))
            ->assertOk()
            ->assertSee('href="'.route('admin.channels.orders.index').'"', false);
    }

    public function test_another_clients_orders_stay_hidden(): void
    {
        $tenant = $this->makeTenant('klien-b');
        $this->as($tenant, function () {
            $this->ingest($this->account('SHOP-B'), 'ORDER-KLIEN-B', 'SPXID999');
        });

        $this->actingAs($this->admin)->get(route('admin.channels.orders.index'))
            ->assertOk()
            ->assertDontSee('ORDER-KLIEN-B');
    }

    public function test_a_user_without_the_order_permission_is_refused(): void
    {
        $staff = User::factory()->create(['role_id' => Role::create(['name' => 'Tamu', 'slug' => 'tamu'])->id]);

        $this->actingAs($staff)->get(route('admin.channels.orders.index'))->assertForbidden();
    }

    protected function ingest($account, string $id, string $tracking): void
    {
        app(ChannelOrderIngestor::class)->ingest($account, new ChannelOrderData(
            externalOrderId: $id,
            status: 'to_ship',
            items: [new ChannelOrderItemData(1, 'P-1', '', 'SKU-A', 'Barang A', '12345')],
            buyerName: 'Pembeli',
            totalAmount: '12345',
            trackingNumber: $tracking,
            orderedAt: now()->subHour(),
            updatedAt: now(),
        ));
    }
}
