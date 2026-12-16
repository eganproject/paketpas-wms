<?php

namespace Tests\Feature\Audit;

use App\Billing\ModuleAccess;
use App\Models\JournalEntry;
use App\Models\Outbound;
use App\Models\Permission;
use App\Models\PurchaseOrder;
use App\Models\ReturnReceipt;
use App\Models\Role;
use App\Models\ShipmentOrder;
use App\Models\StockAdjustment;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\StockService;
use Tests\Feature\Manufacturing\ManufacturingTestCase;

/**
 * Audit integrasi 16 Des 2026: alur lintas modul (pembelian, stok,
 * marketplace, retur, produksi, akuntansi) dan saklar modul dari dashboard
 * pemilik yang benar-benar sampai ke isi jurnal.
 */
class IntegrationAuditDec2026Test extends ManufacturingTestCase
{
    private function userWith(array $slugs): User
    {
        $role = Role::create(['name' => 'Uji '.uniqid(), 'slug' => 'uji-'.uniqid()]);
        $role->permissions()->sync(Permission::whereIn('slug', $slugs)->pluck('id'));

        return User::factory()->create(['role_id' => $role->id]);
    }

    private function setAccounting(bool $open): void
    {
        Tenant::whereKey(1)->update(['module_overrides' => json_encode([ModuleAccess::ACCOUNTING => $open])]);
        app(ModuleAccess::class)->forget();
    }

    private function stockIn(\App\Models\Product $product, int $quantity): void
    {
        $adjustment = StockAdjustment::create([
            'code' => StockAdjustment::nextCode(), 'date' => today()->toDateString(), 'reason' => 'Stok awal', 'status' => StockAdjustment::STATUS_DRAFT,
        ]);
        $adjustment->items()->create(['product_id' => $product->id, 'system_quantity' => $product->fresh()->stock, 'actual_quantity' => $product->fresh()->stock + $quantity]);
        app(StockService::class)->postAdjustment($adjustment->fresh());
    }

    /** Pesanan marketplace 2 pcs senilai 200.000 yang sudah dikirim (QC kemas selesai). */
    private function shippedMarketplaceOrder(\App\Models\Product $product, string $tracking): ShipmentOrder
    {
        $order = ShipmentOrder::create(['tracking_number' => $tracking, 'order_number' => 'INV-'.$tracking, 'marketplace' => 'Shopee', 'buyer_name' => 'Andi']);
        $order->items()->create(['sku' => $product->sku, 'quantity' => 2, 'amount' => 200000, 'product_id' => $product->id]);

        $outbound = Outbound::create([
            'code' => Outbound::nextCode(), 'date' => today()->toDateString(), 'type' => Outbound::TYPE_MARKETPLACE,
            'status' => Outbound::STATUS_DRAFT, 'recipient' => 'Andi', 'tracking_number' => $tracking, 'shipment_order_id' => $order->id, 'resi_verified_at' => now(),
        ]);
        $outbound->items()->create(['product_id' => $product->id, 'quantity' => 2, 'scanned_quantity' => 2]);
        app(StockService::class)->postOutbound($outbound->fresh());

        return $order;
    }

    private function receiveReturn(ShipmentOrder $order, int $quantity, \App\Models\Product $product): ReturnReceipt
    {
        $return = ReturnReceipt::create([
            'code' => ReturnReceipt::nextCode(), 'date' => today()->toDateString(), 'type' => ReturnReceipt::TYPE_MARKETPLACE,
            'sender' => 'Andi', 'marketplace' => 'Shopee', 'tracking_number' => $order->tracking_number,
            'shipment_order_id' => $order->id, 'status' => ReturnReceipt::STATUS_DRAFT, 'resi_verified_at' => now(),
        ]);
        $return->items()->create(['product_id' => $product->id, 'quantity' => $quantity, 'good_quantity' => $quantity, 'damaged_quantity' => 0]);
        app(StockService::class)->postReturn($return->fresh());

        return $return->fresh();
    }

    public function test_purchasing_clerk_sees_purchase_prices_without_selling_price_permission(): void
    {
        $supplier = $this->supplier();
        $product = $this->product('DRESS-01', 60000);
        $this->post(route('admin.purchase-orders.store'), [
            'supplier_id' => $supplier->id, 'date' => today()->toDateString(), 'place' => 1,
            'items' => [['item_type' => 'product', 'product_id' => $product->id, 'quantity' => 10, 'unit_price' => 81234]],
        ])->assertSessionHasNoErrors();
        $order = PurchaseOrder::firstOrFail();

        $clerk = $this->userWith(['purchase-orders.view', 'purchase-orders.create', 'purchase-orders.receive']);
        $item = $this->actingAs($clerk)->getJson(route('admin.purchase-orders.show', $order), ['X-Paketpas-Client' => 'next'])
            ->assertOk()->json('data.order.items.0');
        $this->assertEquals(81234, $item['unit_price'], 'Harga beli PO harus terlihat oleh staf pembelian.');

        // Di luar halaman pembelian, harga jual tetap disembunyikan.
        $outbound = Outbound::create(['code' => Outbound::nextCode(), 'date' => today()->toDateString(), 'type' => Outbound::TYPE_REGULAR,
            'status' => Outbound::STATUS_DRAFT, 'sale_amount' => 777777, 'recipient' => 'Toko']);
        $json = json_encode($this->actingAs($this->userWith(['outbounds.view']))->getJson(route('admin.outbounds.show', $outbound), ['X-Paketpas-Client' => 'next'])->json());
        $this->assertStringNotContainsString('777777', $json);
    }

    public function test_marketplace_return_reverses_the_sale_in_profit_and_loss(): void
    {
        $product = $this->product('KAOS-01', 40000);
        $this->stockIn($product, 10);
        $order = $this->shippedMarketplaceOrder($product, 'SPX001');

        $this->assertSame(200000.0, $this->balance('sales'));
        $this->assertSame(200000.0, $this->balance('marketplace_receivable'));

        // Kembali 1 dari 2 pcs: separuh penjualan dibalik.
        $this->receiveReturn($order, 1, $product);
        $this->assertSame(-100000.0, $this->balance('sales_returns'));
        $this->assertSame(100000.0, $this->balance('marketplace_receivable'));

        // Retur kedua untuk resi yang sama, lebih dari sisa: tidak melebihi penjualannya.
        $this->receiveReturn($order, 5, $product);
        $this->assertSame(-200000.0, $this->balance('sales_returns'));
        $this->assertSame(0.0, $this->balance('marketplace_receivable'));
        $this->assertJournalsBalanced();

        $pl = $this->get(route('admin.financial-reports.profit-loss'))->assertOk();
        $this->assertSame(0.0, (float) $pl->viewData('total_revenue'));
        $this->assertSame(0.0, (float) $this->get(route('admin.financial-reports.balance-sheet'))->viewData('difference'));
    }

    public function test_accounting_switched_on_from_owner_dashboard_catches_up_old_documents(): void
    {
        $this->setAccounting(false);
        $material = $this->material();
        $this->openingStock($material, 10, 1000);
        $product = $this->product('KAOS-01', 40000);
        $this->stockIn($product, 5);
        $this->assertSame(0, JournalEntry::count());

        // Dinyalakan: penyusul terjadwal menjurnal dokumen selama tertutup.
        $this->setAccounting(true);
        $this->artisan('accounting:catch-up')->assertSuccessful();
        $this->assertSame(10000.0, $this->balance('inventory_materials'));
        $this->assertSame(200000.0, $this->balance('inventory_goods'));
        $this->assertJournalsBalanced();

        // Ditutup lalu dibuka lagi: dokumen selama tertutup ikut lagi.
        $this->setAccounting(false);
        $this->artisan('accounting:catch-up')->assertSuccessful();
        $this->stockIn($product, 5);
        $this->setAccounting(true);
        $this->artisan('accounting:catch-up')->assertSuccessful();
        $this->assertSame(400000.0, $this->balance('inventory_goods'));
        $this->assertJournalsBalanced();
    }

    public function test_owner_dashboard_switch_triggers_catch_up_and_warns_about_stranded_stock(): void
    {
        $platform = $this->admin;
        $platform->forceFill(['is_platform_admin' => true])->save();
        $client = app(\App\Tenancy\TenantProvisioner::class)->create('Klien C', 'klien-c', 'Admin C', 'c@contoh.test', 'rahasia123');
        $tenant = $client['tenant'];
        $tenant->forceFill(['module_overrides' => [ModuleAccess::ACCOUNTING => false, ModuleAccess::MULTI_WAREHOUSE => true]])->save();
        app(ModuleAccess::class)->forget();

        // Klien punya stok di gudang kedua, dan dokumen sebelum Akuntansi aktif.
        app(\App\Tenancy\TenantContext::class)->run($tenant->id, function () use ($client) {
            $this->actingAs($client['admin']);
            $second = Warehouse::create(['code' => 'G2', 'name' => 'Gudang Dua']);
            $product = $this->product('KAOS-C', 10000);
            $adjustment = StockAdjustment::create(['code' => StockAdjustment::nextCode(), 'date' => today()->toDateString(), 'reason' => 'Awal',
                'status' => StockAdjustment::STATUS_DRAFT, 'warehouse_id' => $second->id]);
            $adjustment->items()->create(['product_id' => $product->id, 'system_quantity' => 0, 'actual_quantity' => 3]);
            app(StockService::class)->postAdjustment($adjustment->fresh());
        });

        $update = fn (array $modules) => $this->actingAs($platform)->put("/admin/platform/tenants/{$tenant->id}", [
            'name' => $tenant->name, 'is_active' => true, 'modules' => $modules,
        ]);

        $update([ModuleAccess::ACCOUNTING => 'on', ModuleAccess::MULTI_WAREHOUSE => 'on'])->assertSessionHasNoErrors();
        app(\App\Tenancy\TenantContext::class)->run($tenant->id, function () {
            $this->assertSame(30000.0, $this->balance('inventory_goods'), 'Dokumen sebelum Akuntansi dinyalakan ikut dijurnal.');
        });

        $update([ModuleAccess::ACCOUNTING => 'on', ModuleAccess::MULTI_WAREHOUSE => 'off'])
            ->assertSessionHas('success', fn ($message) => str_contains($message, '3 unit stok di gudang selain gudang utama'));
    }

    public function test_inbound_without_po_uses_chosen_counter_account_and_moves_old_balances(): void
    {
        $product = $this->product('KAOS-01', 40000);
        $inbound = \App\Models\Inbound::create(['code' => \App\Models\Inbound::nextCode(), 'date' => now(), 'status' => \App\Models\Inbound::STATUS_DRAFT]);
        $inbound->items()->create(['product_id' => $product->id, 'quantity' => 5]);
        $this->post(route('admin.inbounds.submit', $inbound))->assertSessionHasNoErrors();
        $this->assertSame(5, $product->fresh()->stock);

        // Bawaan: Ekuitas Saldo Awal Persediaan, bukan Barang Diterima Belum Ditagih.
        $this->assertSame(200000.0, $this->balance('inventory_goods'));
        $this->assertSame(200000.0, $this->balance('opening_inventory_equity'));
        $this->assertSame(0.0, $this->balance('grni'));

        // Diganti di Pengaturan Modul: jurnal lama ikut pindah.
        $this->get(route('admin.settings.index'))->assertOk();
        $this->put(route('admin.settings.update', 'accounting'), ['settings' => [
            'accounting.inbound_counter_account' => 'other_payable',
        ]])->assertSessionHasNoErrors();
        $this->assertSame(200000.0, $this->balance('other_payable'));
        $this->assertSame(0.0, $this->balance('opening_inventory_equity'));
        $this->put(route('admin.settings.update', 'accounting'), ['settings' => [
            'accounting.inbound_counter_account' => 'grni',
        ]])->assertSessionHasErrors();

        // Data lama (dijurnal ke GRNI sebelum pembaruan): penyusul jurnal memindahkannya.
        $grni = \App\Models\Account::where('system_key', 'grni')->value('id');
        $payable = \App\Models\Account::where('system_key', 'other_payable')->value('id');
        \App\Models\JournalLine::where('account_id', $payable)->update(['account_id' => $grni]);
        $this->assertSame(200000.0, $this->balance('grni'));
        $this->artisan('accounting:catch-up', ['--force' => true])->assertSuccessful();
        $this->assertSame(0.0, $this->balance('grni'));
        $this->assertSame(200000.0, $this->balance('other_payable'));
        $this->assertJournalsBalanced();

        // Pengguna tanpa izin akun tidak bisa mengubahnya.
        $viewer = $this->userWith(['settings.view', 'settings.update', 'accounts.view']);
        $this->actingAs($viewer)->put(route('admin.settings.update', 'accounting'), ['settings' => [
            'accounting.inbound_counter_account' => 'opening_inventory_equity',
        ]])->assertForbidden();
    }
}
