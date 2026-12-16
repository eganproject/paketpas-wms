<?php

namespace Tests\Feature\Admin;

use App\Models\AppSetting;
use App\Models\Inbound;
use App\Models\Outbound;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pilihan Pengaturan Modul di modul lama benar-benar mengubah aturannya.
 */
class ModuleSettingRulesTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $this->product = Product::create(['sku' => 'KAOS-1', 'name' => 'Kaos', 'unit' => 'pcs', 'min_stock' => 0]);
    }

    private function set(string $key, mixed $value): void
    {
        $this->actingAs($this->admin);
        AppSetting::put($key, is_bool($value) ? ($value ? '1' : '0') : (string) $value);
    }

    private function draftInbound(): Inbound
    {
        $inbound = Inbound::create(['code' => Inbound::nextCode(), 'date' => now(), 'status' => Inbound::STATUS_DRAFT]);
        $inbound->items()->create(['product_id' => $this->product->id, 'quantity' => 5]);

        return $inbound;
    }

    public function test_by_default_an_approver_who_submits_approves_at_once(): void
    {
        $inbound = $this->draftInbound();
        $this->actingAs($this->admin)->post(route('admin.inbounds.submit', $inbound))->assertSessionHas('success');
        $this->assertTrue($inbound->fresh()->isPosted());
    }

    public function test_separate_approver_makes_the_submission_wait_and_blocks_self_approval(): void
    {
        $this->set('approvals.self_approve_inbounds', false);
        $inbound = $this->draftInbound();

        $this->actingAs($this->admin)->post(route('admin.inbounds.submit', $inbound))->assertSessionHas('success');
        $this->assertTrue($inbound->fresh()->isPending());
        $this->assertSame(0, $this->product->fresh()->stock);

        // Pengaju yang sama tidak bisa menyetujui, lewat jalur mana pun.
        $this->actingAs($this->admin)->post(route('admin.inbounds.approve', $inbound))->assertSessionHas('error');
        $this->assertTrue($inbound->fresh()->isPending());

        // Orang kedua yang berwenang bisa.
        $second = User::factory()->create(['role_id' => Role::where('slug', 'admin')->value('id')]);
        $this->actingAs($second)->post(route('admin.inbounds.approve', $inbound))->assertSessionHas('success');
        $this->assertTrue($inbound->fresh()->isPosted());
        $this->assertSame(5, $this->product->fresh()->stock);
    }

    public function test_separate_approver_for_one_type_does_not_touch_others(): void
    {
        $this->set('approvals.self_approve_adjustments', false);
        $inbound = $this->draftInbound();
        $this->actingAs($this->admin)->post(route('admin.inbounds.submit', $inbound));
        $this->assertTrue($inbound->fresh()->isPosted());
    }

    public function test_marketplace_handover_is_never_blocked(): void
    {
        $this->set('approvals.self_approve_outbounds', false);
        $outbound = new Outbound(['type' => Outbound::TYPE_MARKETPLACE]);
        $this->assertTrue(app(\App\Services\ApprovalService::class)->allowsSelfApproval($outbound));
        $manual = new Outbound(['type' => Outbound::TYPE_REGULAR]);
        $this->assertFalse(app(\App\Services\ApprovalService::class)->allowsSelfApproval($manual));
    }

    public function test_supplier_can_be_required_on_inbounds(): void
    {
        $payload = ['date' => now()->toDateString(), 'items' => [['product_id' => $this->product->id, 'quantity' => 2]]];

        $this->actingAs($this->admin)->post(route('admin.inbounds.store'), $payload)->assertSessionHasNoErrors();

        $this->set('inbounds.require_supplier', true);
        $this->actingAs($this->admin)->post(route('admin.inbounds.store'), $payload)->assertSessionHasErrors('supplier_id');

        $supplier = Supplier::create(['code' => 'SUP-1', 'name' => 'Pemasok']);
        $this->actingAs($this->admin)->post(route('admin.inbounds.store'), $payload + ['supplier_id' => $supplier->id])->assertSessionHasNoErrors();
    }

    public function test_adjustment_note_can_be_required(): void
    {
        $payload = ['date' => now()->toDateString(), 'reason' => 'Koreksi salah input', 'items' => [['product_id' => $this->product->id, 'actual_quantity' => 3]]];

        $this->set('adjustments.require_note', true);
        $this->actingAs($this->admin)->post(route('admin.adjustments.store'), $payload)->assertSessionHasErrors('note');
        $this->actingAs($this->admin)->post(route('admin.adjustments.store'), $payload + ['note' => 'Dihitung ulang Budi'])->assertSessionHasNoErrors();
    }

    public function test_sale_amount_can_be_required_for_users_who_see_prices(): void
    {
        $this->product->forceFill(['stock' => 10])->save();
        $payload = ['date' => now()->toDateString(), 'type' => Outbound::TYPE_REGULAR, 'recipient' => 'Budi',
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]]];

        $this->set('sales.require_sale_amount', true);
        $this->actingAs($this->admin)->post(route('admin.outbounds.store'), $payload)->assertSessionHasErrors('sale_amount');
        $this->actingAs($this->admin)->post(route('admin.outbounds.store'), $payload + ['sale_amount' => 50000])->assertSessionHasNoErrors();

        // Yang tidak boleh melihat harga jual tidak dipaksa mengisinya.
        $role = Role::create(['name' => 'Kasir Gudang', 'slug' => 'kasir-gudang']);
        $role->permissions()->sync(Permission::whereIn('slug', ['outbounds.view', 'outbounds.create'])->pluck('id'));
        $clerk = User::factory()->create(['role_id' => $role->id]);
        $this->actingAs($clerk)->post(route('admin.outbounds.store'), $payload)->assertSessionHasNoErrors();
    }

    public function test_qc_scan_quantity_can_be_forced_to_one(): void
    {
        $this->product->forceFill(['stock' => 10])->save();
        $outbound = Outbound::create([
            'code' => Outbound::nextCode(), 'date' => now(), 'type' => Outbound::TYPE_MARKETPLACE, 'recipient' => 'Andi',
            'marketplace' => 'Shopee', 'tracking_number' => 'SPXID1', 'status' => Outbound::STATUS_DRAFT, 'resi_verified_at' => now(),
        ]);
        $outbound->items()->create(['product_id' => $this->product->id, 'quantity' => 3]);

        $this->set('orders.scan_allow_quantity', false);
        $this->actingAs($this->admin)->postJson(route('admin.outbounds.scan.item', $outbound), ['code' => 'KAOS-1', 'quantity' => 3])
            ->assertStatus(422)->assertJsonValidationErrors('quantity');
        $this->actingAs($this->admin)->postJson(route('admin.outbounds.scan.item', $outbound), ['code' => 'KAOS-1'])->assertOk();

        $this->actingAs($this->admin)->getJson(route('admin.outbounds.marketplace'), ['X-Paketpas-Client' => 'next'])
            ->assertJsonPath('data.allowQuantity', false);
    }

    public function test_session_exposes_effective_settings(): void
    {
        $this->set('inbounds.require_supplier', true);
        $this->actingAs($this->admin)->getJson(route('admin.frontend.session'))
            ->assertJsonPath('settings', fn ($settings) => $settings['inbounds.require_supplier'] === true
                && $settings['orders.normal_ship_days'] === 2
                && $settings['approvals.self_approve_inbounds'] === true);
    }

    public function test_opname_can_require_every_line_counted(): void
    {
        $other = Product::create(['sku' => 'KAOS-2', 'name' => 'Kaos 2', 'unit' => 'pcs', 'min_stock' => 0]);
        $this->actingAs($this->admin)->post(route('admin.opnames.store'), [
            'date' => now()->toDateString(), 'scope' => \App\Models\StockOpname::SCOPE_ALL,
        ])->assertRedirect();
        $opname = \App\Models\StockOpname::with('items')->firstOrFail();
        $opname->items->firstWhere('product_id', $this->product->id)->update(['counted_quantity' => 0]);

        $this->set('opnames.require_all_counted', true);
        $this->actingAs($this->admin)->post(route('admin.opnames.submit', $opname))->assertSessionHas('error');
        $this->assertFalse($opname->fresh()->isPosted());

        $this->set('opnames.require_all_counted', false);
        $this->actingAs($this->admin)->post(route('admin.opnames.submit', $opname))->assertSessionHas('success');
        $this->assertTrue($opname->fresh()->isPosted());
        $this->assertNotNull($other->id);
    }

    public function test_return_reason_can_be_required(): void
    {
        $payload = ['date' => now()->toDateString(), 'type' => \App\Models\ReturnReceipt::TYPE_REGULAR, 'sender' => 'Bengkel Jaya',
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'damaged_quantity' => 0]]];

        $this->set('returns.require_reason', true);
        $this->actingAs($this->admin)->post(route('admin.returns.store'), $payload)->assertSessionHasErrors('reason');
        $this->actingAs($this->admin)->post(route('admin.returns.store'), $payload + ['reason' => \App\Models\ReturnReceipt::reasons()[0]])
            ->assertSessionHasNoErrors();
    }
}
