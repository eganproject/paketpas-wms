<?php

namespace Tests\Feature\Admin;

use App\Models\AppSetting;
use App\Models\Outbound;
use App\Models\Product;
use App\Models\ShipmentOrder;
use App\Models\User;
use App\Services\OrderPlanner;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\SeedsShipmentOrders;
use Tests\TestCase;

/**
 * Batas kirim (aturan biasa, Instan, ubah manual), kesiapan stok, dan
 * packing list harian / keseluruhan.
 */
class OrderPlanningTest extends TestCase
{
    use RefreshDatabase;
    use SeedsShipmentOrders;

    protected User $admin;

    protected Product $helena3;

    protected Product $kalea;

    protected const HEADER = ['Order ID', 'Tracking ID', 'Seller SKU', 'Quantity', 'Created Time', 'Paid Time', 'Delivery Option'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-06-12 09:00'));

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();

        $this->helena3 = Product::create(['sku' => 'Helena 3', 'name' => 'Helena - 3', 'unit' => 'pcs', 'min_stock' => 0]);
        $this->kalea = Product::create(['sku' => 'Kalea 1', 'name' => 'Kalea - 1', 'unit' => 'pcs', 'min_stock' => 0]);
    }

    protected function orders(array $rows): void
    {
        $this->seedOrdersFromRows([self::HEADER, ...$rows]);
    }

    protected function stock(Product $product, int $quantity): void
    {
        $product->forceFill(['stock' => $quantity])->save();
    }

    protected function order(string $resi): ShipmentOrder
    {
        app(OrderPlanner::class)->refresh(force: true);

        return ShipmentOrder::where('tracking_number', $resi)->firstOrFail();
    }

    public function test_orders_follow_the_ship_rule_and_express_ships_the_same_day(): void
    {
        AppSetting::put(AppSetting::NORMAL_SHIP_DAYS, '3');

        $this->orders([
            ['580001', 'JX01', 'Helena 3', '1', '10/06/2026 10:00:00', '10/06/2026 11:00:00', 'Hemat'],
            ['580002', 'JX02', 'Helena 3', '1', '11/06/2026 10:00:00', '11/06/2026 10:30:00', 'Instan'],
        ]);

        $this->assertSame('2026-06-13 11:00:00', $this->order('JX01')->ship_by->toDateTimeString());
        $express = $this->order('JX02');
        $this->assertSame('2026-06-11 23:59:59', $express->ship_by->toDateTimeString());
        $this->assertTrue($express->is_priority);
    }

    public function test_fallback_ship_rule_is_changed_from_module_settings(): void
    {
        $this->orders([
            ['580001', 'JX01', 'Helena 3', '1', '10/06/2026 10:00:00', '10/06/2026 11:00:00', 'Hemat'],
        ]);

        $this->actingAs($this->admin)
            ->put(route('admin.settings.update', 'orders'), ['settings' => [AppSetting::NORMAL_SHIP_DAYS => 4]])
            ->assertSessionHas('success');

        $this->assertSame(4, AppSetting::normalShipDays());
        app(OrderPlanner::class)->refresh();
        $this->assertSame('2026-06-14 11:00:00', $this->order('JX01')->ship_by->toDateTimeString());

        // Tombol lama di halaman Pesanan sudah tidak ada.
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('admin.orders.settings'));
    }

    public function test_a_manual_deadline_is_kept_until_reset(): void
    {
        AppSetting::put(AppSetting::NORMAL_SHIP_DAYS, '2');
        $this->orders([
            ['580001', 'JX01', 'Helena 3', '1', '05/06/2026 10:00:00', '05/06/2026 10:00:00', 'Hemat'],
        ]);
        $order = $this->order('JX01');

        $this->actingAs($this->admin)->put(route('admin.orders.deadline', $order), ['ship_by' => '2026-06-13T12:00'])
            ->assertSessionHas('success');

        AppSetting::put(AppSetting::NORMAL_SHIP_DAYS, '5');

        $order = $this->order('JX01');
        $this->assertSame('2026-06-13 12:00:00', $order->ship_by->toDateTimeString());
        $this->assertSame('2026-06-10 10:00:00', $order->computed_ship_by->toDateTimeString());

        $this->actingAs($this->admin)->delete(route('admin.orders.deadline.reset', $order));

        $this->assertSame('2026-06-10 10:00:00', $this->order('JX01')->ship_by->toDateTimeString());
    }

    public function test_stock_goes_to_the_most_urgent_order_first(): void
    {
        $this->stock($this->helena3, 1);

        $this->orders([
            // Dibayar lebih dulu, tetapi resi Instan harus berangkat hari ini.
            ['580001', 'JX01', 'Helena 3', '1', '05/06/2026 10:00:00', '05/06/2026 10:00:00', 'Hemat'],
            ['580002', 'JX02', 'Helena 3', '1', '11/06/2026 10:00:00', '11/06/2026 10:00:00', 'Instan'],
            ['580003', 'JX03', 'Kalea 1', '1', '11/06/2026 10:00:00', '11/06/2026 10:00:00', 'Hemat'],
        ]);

        $this->assertSame(OrderPlanner::READY, $this->order('JX02')->stock_status);
        $waiting = $this->order('JX01');
        $this->assertSame(OrderPlanner::WAITING, $waiting->stock_status);
        $this->assertStringContainsString('Helena 3 kurang 1', $waiting->stock_note);
        $this->assertSame(OrderPlanner::WAITING, $this->order('JX03')->stock_status);

        // Stok datang: resi berikutnya ikut siap.
        $this->stock($this->helena3, 2);
        $this->assertSame(OrderPlanner::READY, $this->order('JX01')->stock_status);
    }

    public function test_items_scanned_but_not_yet_handed_over_are_off_the_shelf(): void
    {
        $this->stock($this->kalea, 1);
        $this->orders([
            ['580001', 'JX01', 'Kalea 1', '1', '10/06/2026 10:00:00', '10/06/2026 10:00:00', 'Hemat'],
            ['580002', 'JX02', 'Kalea 1', '1', '10/06/2026 11:00:00', '10/06/2026 11:00:00', 'Hemat'],
        ]);

        // JX02 sudah di-QC: barangnya sudah diambil dari rak walau stok baru
        // berkurang saat serah terima.
        $packed = ShipmentOrder::where('tracking_number', 'JX02')->firstOrFail();
        $outbound = Outbound::create([
            'code' => Outbound::nextCode(), 'date' => now(), 'type' => Outbound::TYPE_MARKETPLACE,
            'recipient' => 'Pembeli', 'tracking_number' => 'JX02', 'status' => Outbound::STATUS_DRAFT,
            'shipment_order_id' => $packed->id, 'resi_verified_at' => now(),
        ]);
        $outbound->items()->create(['product_id' => $this->kalea->id, 'quantity' => 1, 'scanned_quantity' => 1]);

        $this->assertSame(OrderPlanner::WAITING, $this->order('JX01')->stock_status);
        $this->assertNull($this->order('JX02')->stock_status, 'Sudah QC: tidak perlu dibagi stok lagi.');
    }

    public function test_daily_packing_list_has_only_ready_waybills_most_urgent_first(): void
    {
        $this->stock($this->helena3, 5);

        $this->orders([
            ['580001', 'JX01', 'Helena 3', '1', '08/06/2026 10:00:00', '08/06/2026 10:00:00', 'Hemat'],
            ['580002', 'JX02', 'Helena 3', '2', '03/06/2026 10:00:00', '03/06/2026 10:00:00', 'Hemat'],
            ['580003', 'JX03', 'Kalea 1', '1', '11/06/2026 10:00:00', '11/06/2026 10:00:00', 'Hemat'],
        ]);

        $response = $this->actingAs($this->admin)->get(route('admin.orders.packing'))->assertOk();
        $this->assertSame('harian', $response->viewData('type'));
        $this->assertSame(['JX02', 'JX01'], $response->viewData('resi')->pluck('tracking_number')->all());
        $this->assertSame(3, $response->viewData('rows')->firstWhere('sku', 'Helena 3')['ordered']);

        $all = $this->actingAs($this->admin)->get(route('admin.orders.packing', ['jenis' => 'semua']))->assertOk();
        $this->assertEqualsCanonicalizing(['JX01', 'JX02', 'JX03'], $all->viewData('resi')->pluck('tracking_number')->all());

        $this->actingAs($this->admin)->get(route('admin.orders.packing.excel'))->assertOk();
        $this->actingAs($this->admin)->get(route('admin.orders.packing.pdf'))->assertOk();
    }
}
