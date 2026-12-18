<?php

namespace Tests\Feature\Automation;

use App\Automation\Automations;
use App\Jobs\RunAutomation;
use App\Mail\DailyReportMail;
use App\Mail\ShipSlaAlertMail;
use App\Models\AppSetting;
use App\Models\Inbound;
use App\Models\Material;
use App\Models\Outbound;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\PurchaseOrder;
use App\Models\ShipmentOrder;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Modules\ModuleRegistry;
use App\Modules\ModuleSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Manufacturing\ManufacturingTestCase;

class AutomationTest extends ManufacturingTestCase
{
    protected function enable(string $module, array $values): void
    {
        $definition = app(ModuleRegistry::class)->find($module);
        app(ModuleSettings::class)->put($definition, $values, $this->admin);
    }

    protected function runAutomation(?string $only = null, bool $force = true): void
    {
        $this->artisan('automation:run', array_filter(['--sync' => true, '--force' => $force, '--only' => $only]))->assertSuccessful();
    }

    /** Barang Masuk terposting dari pemasok: jadi pemasok langganan barang itu. */
    protected function receiveFrom(Supplier $supplier, Product $product, int $quantity): void
    {
        $inbound = Inbound::create(['code' => Inbound::nextCode(), 'date' => now(), 'status' => Inbound::STATUS_DRAFT, 'supplier_id' => $supplier->id]);
        $inbound->items()->create(['product_id' => $product->id, 'quantity' => $quantity]);
        $this->post(route('admin.inbounds.submit', $inbound))->assertSessionHasNoErrors();
    }

    protected function sell(Product $product, int $quantity, Carbon $at): void
    {
        $this->travelTo($at);
        $outbound = Outbound::create([
            'code' => Outbound::nextCode(), 'date' => now(), 'type' => Outbound::TYPE_REGULAR,
            'recipient' => 'Pembeli', 'status' => Outbound::STATUS_DRAFT,
        ]);
        $outbound->items()->create(['product_id' => $product->id, 'quantity' => $quantity]);
        $this->post(route('admin.outbounds.submit', $outbound))->assertSessionHasNoErrors();
        $this->travelBack();
    }

    /** Aturan lama (stok minimum + Laporan Restock): modul Prediksi Stok tertutup. Lihat tests/Feature/Forecast. */
    protected function withoutForecastModule(): void
    {
        Tenant::whereKey(1)->update(['module_overrides' => json_encode(['stock_forecast' => false])]);
        app(\App\Billing\ModuleAccess::class)->forget();
    }

    protected function minStock(Product|Material $item, float $min): void
    {
        $item->forceFill(['min_stock' => $min])->save();
    }

    /* ------------------------------------------------------- kerangka --- */

    public function test_everything_is_off_by_default_and_the_scheduler_queues_nothing(): void
    {
        Queue::fake();
        $product = $this->product('LOW-1');
        $this->minStock($product, 10);

        $this->artisan('automation:run')->assertSuccessful();
        $this->artisan('automation:run', ['--force' => true])->assertSuccessful();

        Queue::assertNothingPushed();
        $this->assertSame(0, PurchaseOrder::count());
        $this->assertFalse(module_setting('auto_restock.enabled'));
        $this->assertFalse(module_setting('production_planning.enabled'));
        $this->assertFalse(module_setting('daily_report.enabled'));
        $this->assertFalse(module_setting('ship_sla.enabled'));
    }

    public function test_the_scheduler_only_queues_due_automations_of_active_tenants(): void
    {
        Queue::fake();
        $this->enable('daily_report', ['daily_report.enabled' => true, 'daily_report.hour' => '08']);
        $this->enable('ship_sla', ['ship_sla.enabled' => true]);
        Queue::fake(); // abaikan kiriman langsung saat setelan disimpan

        $this->travelTo(today()->setTime(7, 0));
        $this->artisan('automation:run')->assertSuccessful();
        Queue::assertPushed(RunAutomation::class, 1);
        Queue::assertPushed(RunAutomation::class, fn ($job) => $job->automation === Automations::SHIP_SLA && $job->tenantId === 1);

        $this->travelTo(today()->setTime(8, 5));
        Queue::fake();
        $this->artisan('automation:run')->assertSuccessful();
        Queue::assertPushed(RunAutomation::class, fn ($job) => $job->automation === Automations::DAILY_REPORT);

        // Sudah terkirim hari ini: tidak diantrekan lagi.
        AppSetting::put(Automations::markerKey(Automations::DAILY_REPORT), today()->toDateString());
        Queue::fake();
        $this->artisan('automation:run')->assertSuccessful();
        Queue::assertNotPushed(RunAutomation::class, fn ($job) => $job->automation === Automations::DAILY_REPORT);

        // Klien nonaktif tidak diantrekan sama sekali.
        Tenant::whereKey(1)->update(['is_active' => false]);
        Queue::fake();
        $this->artisan('automation:run')->assertSuccessful();
        Queue::assertNothingPushed();
    }

    public function test_turning_a_daily_automation_on_runs_it_right_away(): void
    {
        Queue::fake();
        $this->enable('auto_restock', ['auto_restock.enabled' => true]);

        Queue::assertPushed(RunAutomation::class, fn ($job) => $job->automation === Automations::RESTOCK);
    }

    public function test_recipient_settings_must_be_valid_emails(): void
    {
        $this->expectException(ValidationException::class);
        $this->enable('daily_report', ['daily_report.recipients' => 'pemilik@toko.id, bukan-email']);
    }

    /* -------------------------------------------------------- restock --- */

    public function test_restock_drafts_one_po_per_regular_supplier_without_double_ordering(): void
    {
        $this->withoutForecastModule();
        $supplier = $this->supplier();
        $shirt = $this->product('KAOS-1', 15000);
        $this->receiveFrom($supplier, $shirt, 2);
        $this->minStock($shirt, 10);
        $orphan = $this->product('TANPA-PEMASOK');
        $this->minStock($orphan, 5);

        $this->enable('auto_restock', ['auto_restock.enabled' => true]);

        $order = PurchaseOrder::with('items')->sole();
        $this->assertSame('auto_restock', $order->origin);
        $this->assertSame(PurchaseOrder::STATUS_DRAFT, $order->status);
        $this->assertSame($supplier->id, $order->supplier_id);
        $this->assertSame([$shirt->id], $order->items->pluck('product_id')->all());
        $this->assertSame(8.0, $order->items[0]->quantity, 'Minimum 10 - stok 2.');
        $this->assertSame(15000.0, $order->items[0]->unit_price, 'Belum pernah di-PO: harga dari HPP.');

        $result = json_decode(AppSetting::query()->whereKey(Automations::resultKey(Automations::RESTOCK))->value('value'), true);
        $this->assertSame(['TANPA-PEMASOK'], $result['without_supplier']);

        // Jalan lagi: draf yang ada dihitung sebagai sedang dipesan.
        $this->runAutomation(Automations::RESTOCK);
        $this->assertSame(1, PurchaseOrder::count());
        $this->assertSame(8.0, $order->fresh('items')->items[0]->quantity);

        // Minimum naik: disambung ke draf yang sama.
        $this->minStock($shirt, 15);
        $this->runAutomation(Automations::RESTOCK);
        $this->assertSame(1, PurchaseOrder::count());
        $this->assertSame(13.0, $order->fresh('items')->items[0]->quantity);

        // Sudah dipesan: tidak dipesan lagi; kekurangan baru jadi draf baru.
        $this->post(route('admin.purchase-orders.place', $order))->assertSessionHasNoErrors();
        $this->runAutomation(Automations::RESTOCK);
        $this->assertSame(1, PurchaseOrder::count());
        $this->minStock($shirt, 20);
        $this->runAutomation(Automations::RESTOCK);
        $this->assertSame(2, PurchaseOrder::count());
        $this->assertSame(5.0, PurchaseOrder::latest('id')->first()->items()->value('quantity'));
    }

    public function test_restock_uses_sales_rate_when_it_needs_more_than_the_minimum(): void
    {
        $this->withoutForecastModule();
        $supplier = $this->supplier();
        $shirt = $this->product('LARIS-1', 10000);
        $this->receiveFrom($supplier, $shirt, 70);
        $this->sell($shirt, 60, now()->subDays(5)); // 60 dalam 30 hari = 2/hari
        $this->minStock($shirt, 10);

        $this->enable('auto_restock', ['auto_restock.enabled' => true, 'auto_restock.cover_days' => 14]);

        // Sasaran 14 hari x 2 = 28, stok 10 -> pesan 18 (lebih besar dari kekurangan minimum 0).
        $this->assertSame(18.0, PurchaseOrder::sole()->items()->value('quantity'));
    }

    public function test_restock_does_nothing_when_the_purchasing_module_is_closed(): void
    {
        $supplier = $this->supplier();
        $shirt = $this->product('KAOS-1');
        $this->receiveFrom($supplier, $shirt, 1);
        $this->minStock($shirt, 10);
        AppSetting::put('auto_restock.enabled', '1');
        Tenant::whereKey(1)->update(['module_overrides' => json_encode(['purchasing' => false])]);

        $this->runAutomation(Automations::RESTOCK);

        $this->assertSame(0, PurchaseOrder::count());
        $this->assertSame(today()->toDateString(), AppSetting::query()->whereKey(Automations::markerKey(Automations::RESTOCK))->value('value'));
    }

    public function test_restock_orders_materials_including_open_production_needs_and_leaves_bom_products_to_planning(): void
    {
        $supplier = $this->supplier();
        $fabric = $this->material('Kain', 'm');
        $this->minStock($fabric, 5);
        // PO lama kain dari pemasok ini (dibatalkan tidak dihitung, jadi dipesan lalu diterima).
        $this->post(route('admin.purchase-orders.store'), [
            'supplier_id' => $supplier->id, 'date' => today()->toDateString(), 'place' => 1,
            'items' => [['item_type' => 'material', 'material_id' => $fabric->id, 'quantity' => 3, 'unit_price' => 20000]],
        ])->assertSessionHasNoErrors();
        $old = PurchaseOrder::sole();
        $this->post(route('admin.purchase-orders.receive.store', $old), [
            'date' => today()->toDateString(), 'items' => [$old->items()->value('id') => 3],
        ])->assertSessionHasNoErrors();

        $dress = $this->product('DRESS-1');
        $this->minStock($dress, 4);
        $this->receiveFrom($supplier, $dress, 1);
        $this->post(route('admin.boms.store'), [
            'product_id' => $dress->id, 'output_quantity' => 1,
            'items' => [['material_id' => $fabric->id, 'quantity' => 2]],
        ])->assertSessionHasNoErrors();
        // Rencana produksi terbuka 4 dress = jatah 8 m kain.
        $this->post(route('admin.production-orders.store'), [
            'date' => today()->toDateString(), 'outputs' => [['product_id' => $dress->id, 'planned_quantity' => 4]],
        ])->assertSessionHasNoErrors();

        $this->enable('auto_restock', ['auto_restock.enabled' => true]);

        $draft = PurchaseOrder::where('origin', 'auto_restock')->with('items')->sole();
        $this->assertSame(['material'], $draft->items->pluck('item_type')->all(), 'Dress punya resep: tidak di-PO.');
        // Bebas = 3 - 8 = -5; minimum 5 -> pesan 10.
        $this->assertSame(10.0, $draft->items[0]->quantity);
        $this->assertSame(20000.0, $draft->items[0]->unit_price, 'Harga PO terakhir.');
    }

    /* --------------------------------------------- perencanaan produksi --- */

    public function test_production_planning_drafts_one_order_and_notes_material_shortages(): void
    {
        $fabric = $this->material('Kain', 'm');
        $this->openingStock($fabric, 3, 20000);
        $dress = $this->product('DRESS-1');
        $this->minStock($dress, 5);
        $this->post(route('admin.boms.store'), [
            'product_id' => $dress->id, 'output_quantity' => 2,
            'items' => [['material_id' => $fabric->id, 'quantity' => 2]],
        ])->assertSessionHasNoErrors();
        $plain = $this->product('BELI-SAJA');
        $this->minStock($plain, 5);

        $this->enable('production_planning', ['production_planning.enabled' => true]);

        $order = ProductionOrder::with(['outputs', 'materials'])->sole();
        $this->assertSame('auto_plan', $order->origin);
        $this->assertSame(ProductionOrder::STATUS_DRAFT, $order->status);
        $this->assertSame([$dress->id], $order->outputs->pluck('product_id')->all());
        $this->assertSame(6, $order->outputs[0]->planned_quantity, 'Butuh 5, dibulatkan ke kelipatan resep (2).');
        $this->assertEqualsWithDelta(6.0, (float) $order->materials[0]->planned_quantity, 0.001);
        $this->assertStringContainsString('kurang 3', $order->note);

        // Jalan lagi: sudah direncanakan, tidak digandakan.
        $this->runAutomation(Automations::PLANNING);
        $this->assertSame(1, ProductionOrder::count());
        $this->assertSame(6, $order->fresh('outputs')->outputs[0]->planned_quantity);
    }

    /* ---------------------------------------------------- laporan harian --- */

    public function test_daily_report_is_sent_once_a_day_after_the_chosen_hour(): void
    {
        Mail::fake();
        $this->minStock($this->product('KRITIS-1'), 3);
        $this->enable('daily_report', [
            'daily_report.enabled' => true, 'daily_report.hour' => '09',
            'daily_report.recipients' => 'Pemilik@Toko.id; gudang@toko.id',
        ]);

        $this->travelTo(today()->setTime(8, 30));
        $this->runAutomation(Automations::DAILY_REPORT, force: false);
        Mail::assertNothingSent();

        $this->travelTo(today()->setTime(9, 10));
        $this->runAutomation(Automations::DAILY_REPORT, force: false);
        $this->runAutomation(Automations::DAILY_REPORT, force: false);

        Mail::assertSent(DailyReportMail::class, 1);
        Mail::assertSent(DailyReportMail::class, function (DailyReportMail $mail) {
            return $mail->hasTo('pemilik@toko.id') && $mail->hasTo('gudang@toko.id')
                && $mail->report['low_stock_count'] === 1
                && str_contains($mail->render(), 'KRITIS-1');
        });
    }

    public function test_daily_report_falls_back_to_super_admins(): void
    {
        Mail::fake();
        $this->enable('daily_report', ['daily_report.enabled' => true]);
        $this->runAutomation(Automations::DAILY_REPORT);

        Mail::assertSent(DailyReportMail::class, fn ($mail) => $mail->hasTo('admin@paketpas.test'));
    }

    /* -------------------------------------------------- pengingat kirim --- */

    protected function order(string $tracking, Carbon $shipBy): ShipmentOrder
    {
        $order = ShipmentOrder::create(['tracking_number' => $tracking, 'order_number' => "ORD-{$tracking}", 'marketplace' => 'Shopee', 'store_name' => 'Toko A']);
        $order->forceFill(['ship_by' => $shipBy])->save();

        return $order;
    }

    public function test_ship_sla_alerts_each_order_once_and_again_when_its_deadline_changes(): void
    {
        Mail::fake();
        $soon = $this->order('RESI-SOON', now()->addHours(2));
        $this->order('RESI-LATE', now()->subHour());
        $this->order('RESI-LATER', now()->addDays(2));
        $this->enable('ship_sla', ['ship_sla.enabled' => true, 'ship_sla.warn_hours' => 6, 'ship_sla.extra_recipients' => 'gudang@toko.id']);

        $this->runAutomation(Automations::SHIP_SLA);
        Mail::assertSent(ShipSlaAlertMail::class, function (ShipSlaAlertMail $mail) {
            $rows = collect($mail->groups)->flatten(1);

            return $mail->hasTo('admin@paketpas.test') && $mail->hasTo('gudang@toko.id')
                && $rows->pluck('tracking')->sort()->values()->all() === ['RESI-LATE', 'RESI-SOON']
                && $rows->firstWhere('tracking', 'RESI-LATE')['overdue'] === true;
        });

        $this->runAutomation(Automations::SHIP_SLA);
        Mail::assertSent(ShipSlaAlertMail::class, 1);

        $soon->forceFill(['ship_by' => now()->addHours(4)])->save();
        $this->runAutomation(Automations::SHIP_SLA);
        Mail::assertSent(ShipSlaAlertMail::class, 2);
    }

    public function test_ship_sla_goes_to_users_with_the_permission_only(): void
    {
        Mail::fake();
        $staff = \App\Models\User::factory()->create([
            'email' => 'staf@toko.id',
            'role_id' => \App\Models\Role::where('slug', 'staff-gudang')->value('id'),
        ]);
        $head = \App\Models\User::factory()->create([
            'email' => 'kepala@toko.id',
            'role_id' => \App\Models\Role::where('slug', 'admin')->value('id'),
        ]);
        $this->order('RESI-1', now()->addHour());
        $this->enable('ship_sla', ['ship_sla.enabled' => true]);

        $this->runAutomation(Automations::SHIP_SLA);

        Mail::assertSent(ShipSlaAlertMail::class, fn ($mail) => $mail->hasTo($head->email) && ! $mail->hasTo($staff->email));
    }

    public function test_dashboard_shows_orders_close_to_their_deadline_only_when_enabled(): void
    {
        $this->order('RESI-1', now()->addHour());
        $this->order('RESI-2', now()->subHour());

        $this->assertNull($this->get(route('admin.dashboard'))->assertOk()->viewData('sla'));

        $this->enable('ship_sla', ['ship_sla.enabled' => true, 'ship_sla.warn_hours' => 3]);
        $sla = $this->get(route('admin.dashboard'))->assertOk()->viewData('sla');

        $this->assertSame(2, $sla['count']);
        $this->assertSame(1, $sla['overdue']);
        $this->assertSame('RESI-2', $sla['orders'][0]['tracking_number']);
    }

    /* ------------------------------------------------ PO ke pemasok --- */

    public function test_ordered_po_can_be_sent_as_pdf_and_prefilled_whatsapp(): void
    {
        $supplier = $this->supplier();
        $supplier->update(['phone' => '0812-3456-7890', 'contact_name' => 'Bu Sari']);
        $shirt = $this->product('KAOS-1');
        $this->post(route('admin.purchase-orders.store'), [
            'supplier_id' => $supplier->id, 'date' => today()->toDateString(),
            'items' => [['item_type' => 'product', 'product_id' => $shirt->id, 'quantity' => 12, 'unit_price' => 25000]],
        ])->assertSessionHasNoErrors();
        $order = PurchaseOrder::sole();

        $share = $this->get(route('admin.purchase-orders.show', $order))->assertOk()->viewData('share');
        $this->assertNull($share['whatsapp_url'], 'Draf belum disetujui: belum bisa dikirim.');
        $this->assertNull($share['public_url']);
        $this->get($share['pdf_url'])->assertOk()->assertHeader('content-type', 'application/pdf');

        $this->post(route('admin.purchase-orders.place', $order))->assertSessionHasNoErrors();
        $share = $this->get(route('admin.purchase-orders.show', $order))->assertOk()->viewData('share');

        $this->assertStringStartsWith('https://wa.me/6281234567890?text=', $share['whatsapp_url']);
        $text = rawurldecode(substr($share['whatsapp_url'], strpos($share['whatsapp_url'], '=') + 1));
        $this->assertStringContainsString('Halo Bu Sari', $text);
        $this->assertStringContainsString($order->code, $text);
        $this->assertStringContainsString('Dress KAOS-1 (KAOS-1) — 12 pcs', $text);
        $this->assertStringContainsString('Rp 300.000', $text);
        $this->assertStringContainsString($share['public_url'], $text);

        // Pemasok membuka tautan tanpa login.
        auth()->logout();
        $this->get($share['public_url'])->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get(route('purchase-orders.shared', ['tenant' => 1, 'purchaseOrder' => $order->id]))->assertForbidden();
        $this->get(str_replace('/po/1/', '/po/2/', $share['public_url']))->assertForbidden();

        // PO dibatalkan: tautan lama mati.
        $order->forceFill(['status' => PurchaseOrder::STATUS_CANCELLED])->save();
        $this->get($share['public_url'])->assertNotFound();
    }

    public function test_auto_drafts_show_their_origin_on_list_pages(): void
    {
        $supplier = $this->supplier();
        $shirt = $this->product('KAOS-1');
        $this->receiveFrom($supplier, $shirt, 1);
        $this->minStock($shirt, 3);
        $this->enable('auto_restock', ['auto_restock.enabled' => true]);

        $rows = $this->get(route('admin.purchase-orders.index'))->assertOk()->viewData('orders');
        $this->assertSame('auto_restock', $rows->first()->origin);
    }
}
