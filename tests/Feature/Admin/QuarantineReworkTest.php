<?php

namespace Tests\Feature\Admin;

use App\Models\DamagedDisposal;
use App\Models\Inbound;
use App\Models\Outbound;
use App\Models\Product;
use App\Models\ProductBundleItem;
use App\Models\ReturnReceipt;
use App\Models\Role;
use App\Models\StockMovement;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Stok karantina: rakit ulang, simpan-langsung-proses, lama ditahan,
 * pemeriksaan kondisi retur buatan mesin, dan temuan rusak saat QC.
 */
class QuarantineReworkTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Product $body;

    protected Product $lid;

    protected Product $set;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();

        $this->body = Product::create(['sku' => 'TPL-BADAN', 'name' => 'Toples Badan', 'unit' => 'pcs']);
        $this->lid = Product::create(['sku' => 'TPL-TUTUP', 'name' => 'Toples Tutup', 'unit' => 'pcs']);
        $this->set = Product::create(['sku' => 'TPL-SET', 'name' => 'Toples Lengkap', 'unit' => 'pcs']);
    }

    /* ----------------------------------------------------- rakit ulang -- */

    public function test_rework_turns_quarantined_parts_into_another_sellable_product(): void
    {
        $this->quarantine($this->body, 3);
        $this->quarantine($this->lid, 2);

        $this->actingAs($this->admin)->post(route('admin.disposals.store'), [
            'date' => now()->toDateString(),
            'action' => DamagedDisposal::ACTION_REWORK,
            'quantities' => [$this->body->id => 2, $this->lid->id => 2],
            'outputs' => [$this->set->id => 2],
            'process' => true,
        ])->assertRedirect();

        $disposal = DamagedDisposal::latest('id')->firstOrFail();

        $this->assertTrue($disposal->isPosted());
        $this->assertSame(1, $this->body->refresh()->damaged_stock);
        $this->assertSame(0, $this->lid->refresh()->damaged_stock);
        $this->assertSame(2, $this->set->refresh()->stock);
        $this->assertSame(0, $this->set->damaged_stock);

        // Bahan dan hasil tercatat di kartu stok dengan dokumen yang sama.
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $this->set->id, 'type' => 'in', 'bucket' => StockMovement::BUCKET_GOOD,
            'quantity' => 2, 'reference_id' => $disposal->id,
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $this->lid->id, 'type' => 'out', 'bucket' => StockMovement::BUCKET_DAMAGED,
            'quantity' => 2, 'reference_id' => $disposal->id,
        ]);
    }

    public function test_rework_can_rebuild_the_same_product(): void
    {
        $this->quarantine($this->body, 3);

        $this->actingAs($this->admin)->post(route('admin.disposals.store'), [
            'date' => now()->toDateString(),
            'action' => DamagedDisposal::ACTION_REWORK,
            'quantities' => [$this->body->id => 3],
            'outputs' => [$this->body->id => 1],
            'process' => true,
        ])->assertRedirect();

        $this->assertSame(0, $this->body->refresh()->damaged_stock);
        $this->assertSame(1, $this->body->stock);
    }

    public function test_rework_without_any_result_is_refused(): void
    {
        $this->quarantine($this->body, 2);

        $this->actingAs($this->admin)->post(route('admin.disposals.store'), [
            'date' => now()->toDateString(),
            'action' => DamagedDisposal::ACTION_REWORK,
            'quantities' => [$this->body->id => 2],
            'outputs' => [$this->set->id => 0],
        ])->assertSessionHasErrors('outputs');

        $this->assertSame(0, DamagedDisposal::count());
        $this->assertSame(2, $this->body->refresh()->damaged_stock);
    }

    public function test_rework_result_can_not_be_a_bundle(): void
    {
        $this->quarantine($this->body, 2);
        $bundle = Product::create(['sku' => 'PKT-2', 'name' => 'Paket Dua', 'unit' => 'pkt', 'type' => Product::TYPE_BUNDLE]);
        ProductBundleItem::create(['bundle_id' => $bundle->id, 'component_id' => $this->body->id, 'quantity' => 2]);

        $this->actingAs($this->admin)->post(route('admin.disposals.store'), [
            'date' => now()->toDateString(),
            'action' => DamagedDisposal::ACTION_REWORK,
            'quantities' => [$this->body->id => 2],
            'outputs' => [$bundle->id => 1],
        ])->assertSessionHasErrors('outputs');

        $this->assertSame(0, DamagedDisposal::count());
    }

    public function test_rework_is_not_offered_for_sellable_stock(): void
    {
        $this->giveStock($this->body, 5);

        $this->actingAs($this->admin)->post(route('admin.disposals.store'), [
            'bucket' => StockMovement::BUCKET_GOOD,
            'date' => now()->toDateString(),
            'action' => DamagedDisposal::ACTION_REWORK,
            'quantities' => [$this->body->id => 1],
            'outputs' => [$this->set->id => 1],
        ])->assertSessionHasErrors('action');
    }

    public function test_a_draft_rework_shows_its_results_and_posts_them_on_approval(): void
    {
        $this->quarantine($this->body, 2);

        $this->actingAs($this->admin)->post(route('admin.disposals.store'), [
            'date' => now()->toDateString(),
            'action' => DamagedDisposal::ACTION_REWORK,
            'quantities' => [$this->body->id => 2],
            'outputs' => [$this->set->id => 1],
        ])->assertRedirect();

        $disposal = DamagedDisposal::latest('id')->firstOrFail();
        $this->assertTrue($disposal->isDraft());
        $this->assertSame(0, $this->set->refresh()->stock);

        $this->actingAs($this->admin)
            ->withHeader('X-Paketpas-Client', 'next')
            ->getJson(route('admin.disposals.show', $disposal))
            ->assertOk()
            ->assertJsonPath('data.disposal.is_rework', true)
            ->assertJsonPath('data.disposal.output_quantity', 1)
            ->assertJsonPath('data.disposal.leaves_the_warehouse', false)
            ->assertJsonPath('data.disposal.outputs.0.product.sku', 'TPL-SET');

        $this->actingAs($this->admin)->post(route('admin.disposals.submit', $disposal));

        $this->assertTrue($disposal->refresh()->isPosted());
        $this->assertSame(1, $this->set->refresh()->stock);
        $this->assertSame(0, $this->body->refresh()->damaged_stock);
    }

    public function test_a_product_listed_as_a_draft_rework_result_can_not_be_deleted(): void
    {
        $this->quarantine($this->body, 1);

        $this->actingAs($this->admin)->post(route('admin.disposals.store'), [
            'date' => now()->toDateString(),
            'action' => DamagedDisposal::ACTION_REWORK,
            'quantities' => [$this->body->id => 1],
            'outputs' => [$this->set->id => 1],
        ])->assertRedirect();

        $this->actingAs($this->admin)->delete(route('admin.products.destroy', $this->set))
            ->assertSessionHas('error', fn (string $message) => str_contains($message, 'hasil rakit ulang'));

        $this->assertModelExists($this->set);
    }

    /* ------------------------------------------- simpan lalu proses -- */

    public function test_staff_without_approval_rights_submit_instead_of_posting(): void
    {
        $this->quarantine($this->body, 2);
        $staff = User::factory()->create(['role_id' => Role::where('slug', 'staff-gudang')->value('id')]);

        $this->actingAs($staff)->post(route('admin.disposals.store'), [
            'date' => now()->toDateString(),
            'action' => DamagedDisposal::ACTION_DISCARD,
            'quantities' => [$this->body->id => 1],
            'process' => true,
        ])->assertRedirect();

        $disposal = DamagedDisposal::latest('id')->firstOrFail();
        $this->assertTrue($disposal->isPending());
        $this->assertSame(2, $this->body->refresh()->damaged_stock);
    }

    public function test_quick_action_preselects_the_action_on_the_form(): void
    {
        $this->quarantine($this->body, 2);

        $this->actingAs($this->admin)
            ->withHeader('X-Paketpas-Client', 'next')
            ->getJson(route('admin.disposals.create', ['product' => $this->body->id, 'action' => 'dirakit_ulang']))
            ->assertOk()
            ->assertJsonPath('data.preselectedAction', 'dirakit_ulang')
            ->assertJsonPath('data.preselected.id', $this->body->id)
            ->assertJsonPath('data.canProcess', true)
            ->assertJsonStructure(['data' => ['outputProducts' => [['id', 'sku', 'name', 'unit']]]]);

        // Tindakan yang tidak berlaku untuk saldonya diabaikan.
        $this->actingAs($this->admin)
            ->withHeader('X-Paketpas-Client', 'next')
            ->getJson(route('admin.disposals.create', ['product' => $this->body->id, 'action' => 'ditandai_rusak']))
            ->assertOk()
            ->assertJsonPath('data.preselectedAction', null);
    }

    /* ------------------------------------------------- lama ditahan -- */

    public function test_quarantine_age_is_shown_and_old_items_can_be_filtered(): void
    {
        $this->travelTo(now()->subDays(40));
        $this->quarantine($this->body, 1);
        $this->travelBack();

        $this->quarantine($this->lid, 1);

        $response = $this->actingAs($this->admin)
            ->withHeader('X-Paketpas-Client', 'next')
            ->getJson(route('admin.disposals.index', ['tab' => 'saldo', 'stok_sort' => 'since', 'stok_dir' => 'asc']))
            ->assertOk()
            ->assertJsonPath('data.summary.aged', 1)
            ->assertJsonPath('data.quarantineAlertDays', 30);

        $rows = collect($response->json('data.damaged.data'))->keyBy('sku');
        $this->assertSame(40, $rows['TPL-BADAN']['quarantine_days']);
        $this->assertSame(0, $rows['TPL-TUTUP']['quarantine_days']);

        $aged = $this->actingAs($this->admin)
            ->withHeader('X-Paketpas-Client', 'next')
            ->getJson(route('admin.disposals.index', ['tab' => 'saldo', 'umur' => 'lama']))
            ->assertOk()
            ->json('data.damaged.data');

        $this->assertSame(['TPL-BADAN'], array_column($aged, 'sku'));
    }

    public function test_quarantine_age_restarts_after_the_balance_was_emptied(): void
    {
        $this->travelTo(now()->subDays(40));
        $this->quarantine($this->body, 1);
        $this->travelBack();

        $this->actingAs($this->admin)->post(route('admin.disposals.store'), [
            'date' => now()->toDateString(),
            'action' => DamagedDisposal::ACTION_DISCARD,
            'quantities' => [$this->body->id => 1],
            'process' => true,
        ]);
        $this->assertSame(0, $this->body->refresh()->damaged_stock);

        $this->quarantine($this->body, 2);

        $this->actingAs($this->admin)
            ->withHeader('X-Paketpas-Client', 'next')
            ->getJson(route('admin.disposals.index', ['tab' => 'saldo']))
            ->assertOk()
            ->assertJsonPath('data.damaged.data.0.quarantine_days', 0)
            ->assertJsonPath('data.summary.aged', 0);
    }

    /* -------------------------------------- kondisi retur belum dicek -- */

    public function test_a_machine_prepared_return_can_not_be_posted_before_inspection(): void
    {
        $return = $this->pendingReturn($this->body, 2);

        $this->actingAs($this->admin)->post(route('admin.returns.submit', $return));

        $this->assertTrue($return->refresh()->isDraft());
        $this->assertSame(0, $this->body->refresh()->stock);

        $this->actingAs($this->admin)
            ->withHeader('X-Paketpas-Client', 'next')
            ->getJson(route('admin.returns.show', $return))
            ->assertOk()
            ->assertJsonPath('data.return.condition_pending', true);
    }

    public function test_the_station_inspection_clears_the_hold_and_sends_damaged_units_to_quarantine(): void
    {
        $return = $this->pendingReturn($this->body, 2);
        $item = $return->items()->firstOrFail();

        $this->actingAs($this->admin)->postJson(route('admin.returns.marketplace.finish', $return), [
            'items' => [$item->id => ['good' => 1, 'damaged' => 1]],
        ])->assertOk();

        $return->refresh();
        $this->assertFalse($return->condition_pending);
        $this->assertTrue($return->isPosted());
        $this->assertSame(1, $this->body->refresh()->stock);
        $this->assertSame(1, $this->body->damaged_stock);
    }

    public function test_editing_the_document_counts_as_inspection(): void
    {
        $return = $this->pendingReturn($this->body, 2);

        $this->actingAs($this->admin)->put(route('admin.returns.update', $return), [
            'date' => now()->toDateString(),
            'type' => ReturnReceipt::TYPE_REGULAR,
            'sender' => 'Pembeli',
            'items' => [['product_id' => $this->body->id, 'quantity' => 2, 'good_quantity' => 0, 'damaged_quantity' => 2]],
        ])->assertSessionHasNoErrors();

        $this->assertFalse($return->refresh()->condition_pending);

        $this->actingAs($this->admin)->post(route('admin.returns.submit', $return));

        $this->assertTrue($return->refresh()->isPosted());
        $this->assertSame(2, $this->body->refresh()->damaged_stock);
        $this->assertSame(0, $this->body->stock);
    }

    /* --------------------------------------------------- temuan QC -- */

    public function test_a_unit_found_damaged_at_qc_moves_to_quarantine_at_once(): void
    {
        $this->giveStock($this->body, 3);
        $staff = User::factory()->create(['role_id' => Role::where('slug', 'staff-gudang')->value('id')]);

        $outbound = Outbound::create([
            'code' => Outbound::nextCode(),
            'date' => now(),
            'type' => Outbound::TYPE_MARKETPLACE,
            'marketplace' => 'Shopee',
            'recipient' => 'Pembeli',
            'tracking_number' => 'SPXQC1',
            'status' => Outbound::STATUS_DRAFT,
            'resi_verified_at' => now(),
        ]);
        $item = $outbound->items()->create(['product_id' => $this->body->id, 'quantity' => 1]);

        $this->actingAs($staff)->postJson(route('admin.outbounds.scan.damaged', $outbound), ['outbound_item_id' => $item->id])
            ->assertOk()
            ->assertJsonPath('item.stock', 2);

        $this->assertSame(2, $this->body->refresh()->stock);
        $this->assertSame(1, $this->body->damaged_stock);

        $disposal = DamagedDisposal::latest('id')->firstOrFail();
        $this->assertTrue($disposal->isPosted());
        $this->assertSame(DamagedDisposal::ACTION_WRITE_OFF, $disposal->action);
        $this->assertStringContainsString('SPXQC1', $disposal->note);
    }

    public function test_qc_damage_waits_for_approval_when_the_client_turned_instant_off(): void
    {
        $this->actingAs($this->admin);
        app(\App\Modules\ModuleSettings::class)->put(new \App\Modules\Definitions\Disposals, [DamagedDisposal::SETTING_QC_DAMAGE_INSTANT => false], $this->admin);
        $this->giveStock($this->body, 3);
        $staff = User::factory()->create(['role_id' => Role::where('slug', 'staff-gudang')->value('id')]);

        $outbound = Outbound::create([
            'code' => Outbound::nextCode(), 'date' => now(), 'type' => Outbound::TYPE_MARKETPLACE,
            'recipient' => 'Pembeli', 'tracking_number' => 'SPXQC3', 'status' => Outbound::STATUS_DRAFT,
        ]);
        $item = $outbound->items()->create(['product_id' => $this->body->id, 'quantity' => 1]);

        $this->actingAs($staff)->postJson(route('admin.outbounds.scan.damaged', $outbound), ['outbound_item_id' => $item->id])
            ->assertOk()
            ->assertJsonPath('posted', false);

        $this->assertTrue(DamagedDisposal::latest('id')->firstOrFail()->isPending());
        $this->assertSame(3, $this->body->refresh()->stock);
    }

    public function test_the_quarantine_alert_days_follow_the_module_setting(): void
    {
        $this->actingAs($this->admin);
        app(\App\Modules\ModuleSettings::class)->put(new \App\Modules\Definitions\Disposals, [DamagedDisposal::SETTING_QUARANTINE_ALERT_DAYS => 7], $this->admin);

        $this->travelTo(now()->subDays(10));
        $this->quarantine($this->body, 1);
        $this->travelBack();

        $this->actingAs($this->admin)
            ->withHeader('X-Paketpas-Client', 'next')
            ->getJson(route('admin.disposals.index', ['tab' => 'saldo']))
            ->assertOk()
            ->assertJsonPath('data.quarantineAlertDays', 7)
            ->assertJsonPath('data.summary.aged', 1);
    }

    public function test_qc_damage_refuses_an_item_from_another_package(): void
    {
        $this->giveStock($this->body, 3);

        $outbound = Outbound::create([
            'code' => Outbound::nextCode(), 'date' => now(), 'type' => Outbound::TYPE_MARKETPLACE,
            'recipient' => 'Pembeli', 'tracking_number' => 'SPXQC2', 'status' => Outbound::STATUS_DRAFT,
        ]);

        $this->actingAs($this->admin)->postJson(route('admin.outbounds.scan.damaged', $outbound), ['outbound_item_id' => 999])
            ->assertStatus(422);

        $this->assertSame(0, DamagedDisposal::count());
        $this->assertSame(3, $this->body->refresh()->stock);
    }

    /* ------------------------------------------------------- bantuan -- */

    protected function quarantine(Product $product, int $quantity): void
    {
        $return = ReturnReceipt::create([
            'code' => ReturnReceipt::nextCode(),
            'date' => now(),
            'type' => ReturnReceipt::TYPE_REGULAR,
            'sender' => 'Pembeli',
            'status' => ReturnReceipt::STATUS_DRAFT,
        ]);
        $return->items()->create([
            'product_id' => $product->id, 'quantity' => $quantity, 'good_quantity' => 0, 'damaged_quantity' => $quantity,
        ]);

        $this->actingAs($this->admin)->post(route('admin.returns.submit', $return));
        $this->assertTrue($return->refresh()->isPosted());
    }

    protected function pendingReturn(Product $product, int $quantity): ReturnReceipt
    {
        $return = ReturnReceipt::create([
            'code' => ReturnReceipt::nextCode(),
            'date' => now(),
            'type' => ReturnReceipt::TYPE_MARKETPLACE,
            'sender' => 'Pembeli Shopee',
            'tracking_number' => 'RTR-'.$product->id,
            'status' => ReturnReceipt::STATUS_DRAFT,
            'resi_verified_at' => now(),
            'condition_pending' => true,
        ]);
        $return->items()->create([
            'product_id' => $product->id, 'quantity' => $quantity, 'good_quantity' => $quantity, 'damaged_quantity' => 0,
        ]);

        return $return;
    }

    protected function giveStock(Product $product, int $quantity): void
    {
        $inbound = Inbound::create(['code' => Inbound::nextCode(), 'date' => now(), 'status' => Inbound::STATUS_DRAFT]);
        $inbound->items()->create(['product_id' => $product->id, 'quantity' => $quantity]);

        $this->actingAs($this->admin)->post(route('admin.inbounds.submit', $inbound));
    }
}
