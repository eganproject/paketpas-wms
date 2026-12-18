<?php

namespace Tests\Feature\Forecast;

use App\Automation\DailyReportSender;
use App\Inventory\Forecast\ForecastRow;
use App\Inventory\Forecast\ForecastSettings;
use App\Inventory\Forecast\StockForecaster;
use App\Models\Inbound;
use App\Models\Outbound;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\Warehouse;
use App\Modules\ModuleRegistry;
use App\Modules\ModuleSettings;
use Illuminate\Support\Carbon;
use Tests\Feature\Manufacturing\ManufacturingTestCase;

class StockForecastTest extends ManufacturingTestCase
{
    protected function receive(Product $product, int $quantity, ?Supplier $supplier = null, ?int $warehouseId = null): void
    {
        $inbound = Inbound::create(['code' => Inbound::nextCode(), 'date' => now(), 'status' => Inbound::STATUS_DRAFT, 'supplier_id' => $supplier?->id]);
        if ($warehouseId) {
            $inbound->forceFill(['warehouse_id' => $warehouseId])->save();
        }
        $inbound->items()->create(['product_id' => $product->id, 'quantity' => $quantity]);
        $this->post(route('admin.inbounds.submit', $inbound))->assertSessionHasNoErrors();
    }

    protected function sell(Product $product, int $quantity, Carbon $at, ?int $warehouseId = null): void
    {
        $this->travelTo($at);
        $outbound = Outbound::create([
            'code' => Outbound::nextCode(), 'date' => now(), 'type' => Outbound::TYPE_REGULAR,
            'recipient' => 'Pembeli', 'status' => Outbound::STATUS_DRAFT,
        ]);
        if ($warehouseId) {
            $outbound->forceFill(['warehouse_id' => $warehouseId])->save();
        }
        $outbound->items()->create(['product_id' => $product->id, 'quantity' => $quantity]);
        $this->post(route('admin.outbounds.submit', $outbound))->assertSessionHasNoErrors();
        $this->travelBack();
    }

    /** Stok 40, terjual 60 dalam 30 hari (21 di 7 hari terakhir). */
    protected function fastSeller(string $sku = 'KAOS-1', ?Supplier $supplier = null): Product
    {
        $product = $this->product($sku, 20000);
        $this->receive($product, 100, $supplier);
        $this->sell($product, 39, now()->subDays(20));
        $this->sell($product, 21, now()->subDays(2));

        return $product;
    }

    protected function forecast(?int $warehouseId = null): \Illuminate\Support\Collection
    {
        return app(StockForecaster::class)->rows(new ForecastSettings(30, 7, 3, 14, 60), $warehouseId);
    }

    protected function next(): self
    {
        return $this->withHeader('X-Paketpas-Client', 'next');
    }

    public function test_rate_days_left_order_date_and_suggestion(): void
    {
        $product = $this->fastSeller();
        $row = $this->forecast()[$product->id];

        $this->assertSame(60, $row->sold);
        $this->assertSame(21, $row->soldRecent);
        $this->assertEqualsWithDelta(2.0, $row->averagePerDay, 0.001);
        $this->assertEqualsWithDelta(3.0, $row->recentPerDay, 0.001);
        // Lonjakan 7 hari terakhir: nilai tengah dipakai.
        $this->assertEqualsWithDelta(2.5, $row->perDay, 0.001);
        $this->assertSame('naik', $row->trend);
        $this->assertSame(40, $row->available);
        $this->assertEqualsWithDelta(16.0, $row->daysLeft, 0.001);
        $this->assertSame(today()->addDays(16)->toDateString(), $row->stockoutDate()->toDateString());
        $this->assertSame(today()->addDays(6)->toDateString(), $row->orderByDate()->toDateString());
        // 16 hari > waktu tunggu+pengaman (10), <= 17: pesan minggu ini.
        $this->assertSame(ForecastRow::SEGERA, $row->status);
        // 2,5 x (7 + 3 + 14) = 60 - 40 tersedia.
        $this->assertSame(20, $row->suggested);
        $this->assertFalse($row->isDead);

        // Waktu tunggu lebih panjang: harus dipesan sekarang.
        $late = app(StockForecaster::class)->rows(new ForecastSettings(30, 14, 3, 14, 60))[$product->id];
        $this->assertSame(ForecastRow::PESAN, $late->status);
        $this->assertSame((int) ceil(2.5 * 31) - 40, $late->suggested);
    }

    public function test_committed_orders_reduce_available_and_open_po_covers_the_need(): void
    {
        $supplier = $this->supplier();
        $product = $this->fastSeller('KAOS-2', $supplier);

        // 30 unit sudah dijanjikan ke pesanan yang belum dikirim.
        $pending = Outbound::create(['code' => Outbound::nextCode(), 'date' => now(), 'type' => Outbound::TYPE_REGULAR, 'recipient' => 'X', 'status' => Outbound::STATUS_DRAFT]);
        $pending->items()->create(['product_id' => $product->id, 'quantity' => 30]);

        $row = $this->forecast()[$product->id];
        $this->assertSame(10, $row->available);
        $this->assertSame(ForecastRow::PESAN, $row->status);
        $this->assertSame(50, $row->suggested);

        $po = app(\App\Purchasing\Purchasing::class)->saveDraft(null, ['supplier_id' => $supplier->id, 'date' => today()->toDateString()], [
            ['item_type' => 'product', 'product_id' => $product->id, 'material_id' => null, 'quantity' => 50, 'unit_price' => 20000],
        ]);
        $this->assertNotNull($po->id);

        $covered = $this->forecast()[$product->id];
        $this->assertSame(50, $covered->incoming);
        $this->assertSame(ForecastRow::DIPESAN, $covered->status);
        $this->assertSame(0, $covered->suggested);
    }

    public function test_dead_stock_counts_days_since_last_sale_or_creation(): void
    {
        $this->travelTo(now()->subDays(90));
        $never = $this->product('LAMA-1', 10000);
        $this->receive($never, 10);
        $old = $this->product('LAMA-2', 5000);
        $this->receive($old, 10);
        $this->travelBack();

        $this->sell($old, 2, now()->subDays(70));
        $fresh = $this->product('BARU-1', 5000);
        $this->receive($fresh, 10); // baru dibuat, belum laku: belum mati.
        $soldOut = $this->product('HABIS-1');
        $this->sell($this->tap($soldOut, 3), 3, now()->subDays(80)); // stok 0: bukan stok mati.

        $rows = $this->forecast();
        $this->assertTrue($rows[$never->id]->isDead);
        $this->assertNull($rows[$never->id]->idleDays);
        $this->assertTrue($rows[$old->id]->isDead);
        $this->assertSame(70, $rows[$old->id]->idleDays);
        $this->assertFalse($rows[$fresh->id]->isDead);
        $this->assertFalse($rows[$soldOut->id]->isDead);

        $this->next()->get(route('admin.reports.forecast', ['tab' => 'mati']))
            ->assertOk()
            ->assertJsonPath('data.summary.dead', 2)
            ->assertJsonPath('data.summary.dead_units', 18)
            ->assertJsonPath('data.summary.stock_value', 140000)
            ->assertJsonPath('data.rows.data.0.sku', 'LAMA-1')
            ->assertJsonPath('data.rows.data.1.sku', 'LAMA-2');
    }

    /** Stok awal untuk barang yang lalu dijual habis. */
    private function tap(Product $product, int $quantity): Product
    {
        $this->travelTo(now()->subDays(85));
        $this->receive($product, $quantity);
        $this->travelBack();

        return $product;
    }

    public function test_per_warehouse_uses_that_warehouse_stock_and_sales(): void
    {
        $branch = Warehouse::create(['code' => 'SBY', 'name' => 'Gudang Surabaya']);
        $product = $this->product('KAOS-3', 1000);
        $this->receive($product, 50);
        $this->receive($product, 20, null, $branch->id);
        $this->sell($product, 14, now()->subDays(3), $branch->id);

        $total = $this->forecast()[$product->id];
        $this->assertSame(56, $total->stock);
        $this->assertSame(14, $total->sold);

        $atBranch = $this->forecast($branch->id)[$product->id];
        $this->assertSame(6, $atBranch->stock);
        $this->assertSame(14, $atBranch->sold);
        $this->assertSame(ForecastRow::PESAN, $atBranch->status);

        $atMain = $this->forecast(Warehouse::defaultId())[$product->id];
        $this->assertSame(50, $atMain->stock);
        $this->assertSame(0, $atMain->sold);
        $this->assertSame(ForecastRow::DIAM, $atMain->status);

        $this->next()->get(route('admin.reports.forecast', ['gudang' => $branch->id, 'view' => 'semua']))
            ->assertOk()
            ->assertJsonPath('data.filters.warehouse', $branch->id)
            ->assertJsonCount(2, 'data.options.warehouses')
            ->assertJsonPath('data.rows.data.0.stock', 6);
    }

    public function test_draft_po_button_splits_by_supplier_and_never_doubles(): void
    {
        $supplier = $this->supplier();
        $product = $this->fastSeller('KAOS-4', $supplier);
        $orphan = $this->fastSeller('TANPA-PEMASOK');

        $this->post(route('admin.reports.forecast.draft-po'), ['product_ids' => [$product->id, $orphan->id]])
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'TANPA-PEMASOK'));

        $po = PurchaseOrder::with('items')->sole();
        $this->assertSame($supplier->id, $po->supplier_id);
        $this->assertSame(PurchaseOrder::STATUS_DRAFT, $po->status);
        $this->assertSame(today()->addDays(7)->toDateString(), $po->expected_date->toDateString());
        $this->assertEquals(20, $po->items->sole()->quantity);

        // Klik lagi: kebutuhan sudah tertutup draf, tidak ada PO kembar.
        $this->post(route('admin.reports.forecast.draft-po'), ['product_ids' => [$product->id]])->assertSessionHas('error');
        $this->assertSame(1, PurchaseOrder::count());
    }

    public function test_auto_restock_orders_forecast_items_only_when_module_is_open(): void
    {
        $supplier = $this->supplier();
        $product = $this->product('KAOS-5', 20000);
        $this->receive($product, 100, $supplier);
        $this->sell($product, 90, now()->subDays(5)); // 3/hari, sisa 10: habis 3 hari lagi, min stok 0.

        Tenant::whereKey(1)->update(['module_overrides' => ['stock_forecast' => false]]);
        app(\App\Billing\ModuleAccess::class)->forget();

        // Menyalakan langsung menjalankan sekali (antrean sync di tes).
        $definition = app(ModuleRegistry::class)->find('auto_restock');
        app(ModuleSettings::class)->put($definition, ['auto_restock.enabled' => true], $this->admin);
        $this->artisan('automation:run', ['--sync' => true, '--force' => true, '--only' => 'auto_restock'])->assertSuccessful();
        $this->assertSame(0, PurchaseOrder::count(), 'tanpa modul prediksi: hanya di bawah stok minimum');

        Tenant::whereKey(1)->update(['module_overrides' => null]);
        app(\App\Billing\ModuleAccess::class)->forget();
        $this->artisan('automation:run', ['--sync' => true, '--force' => true, '--only' => 'auto_restock'])->assertSuccessful();

        $po = PurchaseOrder::with('items')->sole();
        $this->assertSame('auto_restock', $po->origin);
        $this->assertSame($supplier->id, $po->supplier_id);
        // laju 90/30 = 3 (7 hari terakhir 90/7 lebih cepat -> (3 + 12,86)/2 = 7,93); 7,93 x 24 = 191 - 10.
        $this->assertEquals((int) ceil((3 + 90 / 7) / 2 * 24) - 10, $po->items->sole()->quantity);
        $this->assertStringStartsWith('Prediksi:', $po->items->sole()->note);
    }

    public function test_daily_report_includes_forecast_only_when_module_is_open(): void
    {
        $this->fastSeller('KAOS-6');

        $report = app(DailyReportSender::class)->build(today()->subDay());
        $this->assertSame(0, $report['forecast']['need_count']);
        $this->assertSame(1, $report['forecast']['soon_count']);
        $html = view('mail.daily-report', ['report' => $report])->render();
        $this->assertStringContainsString('Prediksi stok', $html);

        Tenant::whereKey(1)->update(['module_overrides' => ['stock_forecast' => false]]);
        app(\App\Billing\ModuleAccess::class)->forget();
        $this->assertNull(app(DailyReportSender::class)->build(today()->subDay())['forecast']);
    }

    public function test_cost_is_hidden_without_permission_and_page_closes_with_module(): void
    {
        $this->travelTo(now()->subDays(90));
        $product = $this->product('LAMA-9', 10000);
        $this->receive($product, 5);
        $this->travelBack();

        $staff = \App\Models\User::factory()->create(['role_id' => \App\Models\Role::where('slug', 'staff-gudang')->value('id')]);
        $response = $this->actingAs($staff)->next()->get(route('admin.reports.forecast', ['tab' => 'mati']))->assertOk();
        $this->assertArrayNotHasKey('stock_value', $response->json('data.summary'));
        $this->assertArrayNotHasKey('cost', $response->json('data.rows.data.0'));
        $this->assertArrayNotHasKey('nilai', $response->json('data.options.sorts'));
        $this->actingAs($staff)->get(route('admin.reports.forecast.export'))->assertForbidden();

        Tenant::whereKey(1)->update(['module_overrides' => ['stock_forecast' => false]]);
        $this->actingAs($this->admin)->next()->get(route('admin.reports.forecast'))->assertForbidden();
    }
}
