<?php

namespace Tests\Feature\Frontend;

use App\Models\DamagedDisposal;
use App\Models\Product;
use App\Models\ReturnReceipt;
use App\Models\Role;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Data yang dibaca halaman Penerimaan Retur, Penyesuaian Stok, Barang Rusak,
 * dan Stok Opname di tampilan Next.js
 * (frontend/src/app/{returns,adjustments,disposals,opnames}).
 */
class ReturnsAdjustmentsDisposalsOpnamesPagesTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();

        $this->product = Product::create([
            'sku' => 'FLT-OLI', 'barcode' => '8991234500035', 'name' => 'Filter Oli',
            'unit' => 'pcs', 'min_stock' => 0, 'category' => 'Filter', 'location' => 'R1-01',
        ]);
        $this->product->forceFill(['stock' => 10, 'damaged_stock' => 3])->save();
    }

    protected function next(string $uri, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->admin)->getJson($uri, ['X-Paketpas-Client' => 'next']);
    }

    protected function staff(): User
    {
        return User::factory()->create(['role_id' => Role::where('slug', 'staff-gudang')->value('id')]);
    }

    protected function adjustment(): StockAdjustment
    {
        $adjustment = StockAdjustment::create([
            'code' => StockAdjustment::nextCode(), 'date' => now(), 'bucket' => StockMovement::BUCKET_GOOD,
            'reason' => 'Barang hilang', 'status' => StockAdjustment::STATUS_DRAFT,
        ]);
        $adjustment->items()->create(['product_id' => $this->product->id, 'system_quantity' => 10, 'actual_quantity' => 7]);

        return $adjustment;
    }

    protected function opname(): StockOpname
    {
        $this->actingAs($this->admin)->post(route('admin.opnames.store'), [
            'date' => now()->toDateString(),
            'scope' => StockOpname::SCOPE_ALL,
        ])->assertRedirect();

        $opname = StockOpname::with('items')->firstOrFail();
        $opname->items->first()->forceFill(['counted_quantity' => 8, 'counted_by' => $this->admin->id, 'counted_at' => now()])->save();

        return $opname;
    }

    protected function returnReceipt(array $attributes = []): ReturnReceipt
    {
        $return = ReturnReceipt::create($attributes + [
            'code' => ReturnReceipt::nextCode(), 'date' => now(), 'type' => ReturnReceipt::TYPE_REGULAR,
            'sender' => 'Pembeli', 'status' => ReturnReceipt::STATUS_DRAFT,
        ]);
        $return->items()->create(['product_id' => $this->product->id, 'quantity' => 2, 'good_quantity' => 1, 'damaged_quantity' => 1]);
        $return->foreignItems()->create(['description' => 'Kaos merek lain', 'quantity' => 1]);

        return $return;
    }

    protected function disposal(array $attributes = []): DamagedDisposal
    {
        $disposal = DamagedDisposal::create($attributes + [
            'code' => DamagedDisposal::nextCode(), 'date' => now(), 'bucket' => StockMovement::BUCKET_DAMAGED,
            'action' => DamagedDisposal::ACTION_DISCARD, 'status' => DamagedDisposal::STATUS_DRAFT,
        ]);
        $disposal->items()->create(['product_id' => $this->product->id, 'quantity' => 2]);

        return $disposal;
    }

    /* ------------------------------------------------ penyesuaian stok --- */

    public function test_adjustment_pages_send_their_computed_fields(): void
    {
        $adjustment = $this->adjustment();

        $this->next(route('admin.adjustments.index'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.adjustments.index')
            ->assertJsonPath('data.adjustments.data.0.code', $adjustment->code)
            ->assertJsonPath('data.adjustments.data.0.status_label', $adjustment->statusLabel())
            ->assertJsonStructure(['data' => ['adjustments' => ['data', 'meta'], 'reasons']]);

        $this->next(route('admin.adjustments.show', $adjustment))
            ->assertOk()
            ->assertJsonPath('view', 'admin.adjustments.show')
            ->assertJsonPath('data.adjustment.decrease_quantity', 3)
            ->assertJsonPath('data.adjustment.increase_quantity', 0)
            ->assertJsonPath('data.adjustment.changed_count', 1)
            ->assertJsonPath('data.adjustment.items.0.product.sku', 'FLT-OLI');

        $this->next(route('admin.adjustments.create'))
            ->assertOk()
            ->assertJsonStructure(['data' => ['code', 'products', 'reasons']]);

        $this->next(route('admin.adjustments.edit', $adjustment))
            ->assertOk()
            ->assertJsonPath('data.adjustment.items.0.actual_quantity', 7);
    }

    public function test_adjustment_validation_errors_come_back_per_field(): void
    {
        $this->actingAs($this->admin)
            ->postJson(route('admin.adjustments.store'), ['date' => '', 'items' => []], ['X-Paketpas-Client' => 'next'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['date']);
    }

    /* ------------------------------------------------------ stok opname -- */

    public function test_opname_show_sends_variance_to_approvers(): void
    {
        $opname = $this->opname();

        $this->next(route('admin.opnames.index'))
            ->assertOk()
            ->assertJsonPath('data.opnames.data.0.code', $opname->code)
            ->assertJsonPath('data.opnames.data.0.scope_label', 'Seluruh gudang');

        $response = $this->next(route('admin.opnames.show', $opname))
            ->assertOk()
            ->assertJsonPath('view', 'admin.opnames.show')
            ->assertJsonPath('data.maySeeVariance', true)
            ->assertJsonPath('data.items.data.0.system_quantity', 10)
            ->assertJsonPath('data.items.data.0.difference', -2)
            ->assertJsonPath('data.summary.total', 1)
            ->assertJsonPath('data.summary.counted', 1)
            ->assertJsonStructure(['data' => ['progressPercentage', 'postingBlockers', 'accuracy' => ['records', 'units', 'absolute_variance'], 'contributors']]);

        $this->assertSame(100, (int) $response->json('data.progressPercentage'));
    }

    public function test_opname_show_hides_recorded_balances_from_counters(): void
    {
        $opname = $this->opname();
        $staff = $this->staff();

        $response = $this->next(route('admin.opnames.show', $opname), $staff)
            ->assertOk()
            ->assertJsonPath('data.maySeeVariance', false)
            ->assertJsonPath('data.accuracy', null)
            ->assertJsonPath('data.items.data.0.counted_quantity', 8)
            ->assertJsonPath('data.items.data.0.difference', null)
            ->assertJsonPath('data.items.data.0.product.sku', 'FLT-OLI');

        $item = $response->json('data.items.data.0');
        $this->assertArrayNotHasKey('system_quantity', $item);
        $this->assertArrayNotHasKey('applied_difference', $item);
        $this->assertArrayNotHasKey('stock', $item['product']);
        $this->assertArrayNotHasKey('damaged_stock', $item['product']);
        $this->assertSame(['total', 'counted'], array_keys($response->json('data.summary')));
        $this->assertArrayNotHasKey('variance', $response->json('data.contributors.0'));

        // Halaman Blade tetap dihitung di view, tanpa data tambahan.
        $this->actingAs($staff)->get(route('admin.opnames.show', $opname))
            ->assertOk()
            ->assertViewMissing('summary');
    }

    public function test_opname_station_and_create_pages(): void
    {
        $opname = $this->opname();

        $this->next(route('admin.opnames.station', $opname))
            ->assertOk()
            ->assertJsonPath('view', 'admin.opnames.station')
            ->assertJsonStructure(['data' => ['opname' => ['id', 'code', 'is_editable'], 'progress']]);

        $this->next(route('admin.opnames.create'))
            ->assertOk()
            ->assertJsonPath('data.categories', ['Filter'])
            ->assertJsonPath('data.locations', ['R1-01']);
    }

    /* ---------------------------------------------------- retur masuk ---- */

    public function test_return_pages_send_their_items_and_people(): void
    {
        $return = $this->returnReceipt();

        $this->next(route('admin.returns.index'))
            ->assertOk()
            ->assertJsonPath('data.returns.data.0.code', $return->code)
            ->assertJsonStructure(['data' => ['returns' => ['data', 'meta'], 'marketplaces']]);

        $this->next(route('admin.returns.show', $return))
            ->assertOk()
            ->assertJsonPath('view', 'admin.returns.show')
            ->assertJsonPath('data.return.items.0.product.sku', 'FLT-OLI')
            ->assertJsonPath('data.return.foreign_items.0.description', 'Kaos merek lain')
            ->assertJsonPath('data.return.foreign_items.0.photo_url', null)
            ->assertJsonStructure(['data' => ['return' => ['status_label', 'is_editable', 'submitter', 'approver', 'rejecter'], 'neverShipped']]);

        $this->next(route('admin.returns.edit', $return))
            ->assertOk()
            ->assertJsonPath('data.return.items.0.good_quantity', 1);

        $this->next(route('admin.returns.create', ['type' => 'marketplace']))
            ->assertOk()
            ->assertJsonPath('data.defaultType', ReturnReceipt::TYPE_MARKETPLACE);

        $this->next(route('admin.returns.marketplace'))
            ->assertOk()
            ->assertJsonPath('view', 'admin.returns.marketplace')
            ->assertJsonStructure(['data' => ['reasons', 'pending']]);
    }

    public function test_return_scan_without_a_resi_redirects_back_to_the_document(): void
    {
        $return = $this->returnReceipt();

        $response = $this->next(route('admin.returns.scan', $return))->assertOk();

        $this->assertStringContainsString('/admin/returns/'.$return->id, (string) $response->json('redirect'));
        $this->assertNotEmpty($response->json('flash'));
    }

    /* ---------------------------------------------------- barang rusak --- */

    public function test_disposal_index_sends_each_tab_alone(): void
    {
        $supplier = Supplier::create(['code' => Supplier::nextCode(), 'name' => 'PT Sumber', 'is_active' => true]);
        $disposal = $this->disposal();
        $late = $this->disposal([
            'action' => DamagedDisposal::ACTION_RETURN, 'supplier_id' => $supplier->id,
            'status' => DamagedDisposal::STATUS_POSTED, 'posted_at' => now()->subDays(30),
            'return_status' => DamagedDisposal::RETURN_SENT, 'shipped_at' => now()->subDays(30),
        ]);

        $this->next(route('admin.disposals.index'))
            ->assertOk()
            ->assertJsonPath('data.tab', 'saldo')
            ->assertJsonPath('data.damaged.data.0.sku', 'FLT-OLI')
            ->assertJsonPath('data.disposals', null)
            ->assertJsonPath('data.returns', null)
            ->assertJsonPath('data.incoming', null)
            ->assertJsonPath('data.summary.units', 3)
            ->assertJsonStructure(['data' => ['alertDays', 'summary' => ['open_returns', 'overdue_returns', 'units', 'skus', 'pending', 'documents']]]);

        $riwayat = $this->next(route('admin.disposals.index', ['tab' => 'riwayat']))
            ->assertOk()
            ->assertJsonPath('data.damaged', null);
        $codes = collect($riwayat->json('data.disposals.data'))->keyBy('code');
        $this->assertSame(1, $codes[$disposal->code]['items_count']);
        $this->assertSame(2, (int) $codes[$disposal->code]['items_sum_quantity']);
        $this->assertTrue($codes[$disposal->code]['is_from_damaged']);
        $this->assertTrue($codes[$late->code]['tracks_supplier_return']);

        $this->next(route('admin.disposals.index', ['tab' => 'pemasok']))
            ->assertOk()
            ->assertJsonPath('data.returns.data.0.code', $late->code)
            ->assertJsonPath('data.returns.data.0.supplier.name', 'PT Sumber')
            ->assertJsonPath('data.returns.data.0.outstanding_quantity', 2)
            ->assertJsonPath('data.overdueIds', [$late->id])
            ->assertJsonPath('data.suppliers.0.name', 'PT Sumber');

        $this->next(route('admin.disposals.index', ['tab' => 'masuk']))
            ->assertOk()
            ->assertJsonStructure(['data' => ['incoming' => ['data', 'meta']]]);

        $this->next(route('admin.disposals.show', $late))
            ->assertOk()
            ->assertJsonPath('data.returnOverdue', true)
            ->assertJsonPath('data.disposal.is_return_sent', true)
            ->assertJsonPath('data.disposal.items.0.outstanding_quantity', 2)
            ->assertJsonStructure(['data' => ['disposal' => ['submitter', 'approver', 'rejecter', 'posting_blockers', 'action_label']]]);

        $this->next(route('admin.disposals.create', ['product' => $this->product->id]))
            ->assertOk()
            ->assertJsonPath('data.bucket', 'damaged')
            ->assertJsonPath('data.preselected.id', $this->product->id);
    }

    public function test_disposal_validation_errors_come_back_per_field(): void
    {
        $this->actingAs($this->admin)
            ->postJson(route('admin.disposals.store'), [
                'bucket' => 'damaged', 'date' => now()->toDateString(), 'action' => DamagedDisposal::ACTION_RETURN,
                'quantities' => [$this->product->id => 1],
            ], ['X-Paketpas-Client' => 'next'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['supplier_id']);
    }

    /* ------------------------------------------------ hak akses, tenant -- */

    public function test_permissions_are_enforced_on_json_requests(): void
    {
        $staff = $this->staff();
        $adjustment = $this->adjustment();
        $disposal = $this->disposal();

        $this->next(route('admin.adjustments.index'), $staff)->assertOk();
        $this->actingAs($staff)
            ->postJson(route('admin.adjustments.approve', $adjustment), [], ['X-Paketpas-Client' => 'next'])
            ->assertForbidden();
        $this->actingAs($staff)
            ->deleteJson(route('admin.disposals.destroy', $disposal), [], ['X-Paketpas-Client' => 'next'])
            ->assertForbidden();
        $this->actingAs($staff)
            ->postJson(route('admin.disposals.return-settings'), ['alert_days' => 7], ['X-Paketpas-Client' => 'next'])
            ->assertForbidden();

        $nobody = User::factory()->create(['role_id' => Role::create(['name' => 'Tamu', 'slug' => 'tamu'])->id]);
        $this->next(route('admin.opnames.index'), $nobody)->assertForbidden();
        $this->next(route('admin.returns.index'), $nobody)->assertForbidden();
    }

    public function test_documents_stay_with_their_tenant(): void
    {
        $this->adjustment();
        $this->returnReceipt(['sender' => 'Pengirim Milik A']);
        $this->disposal(['note' => 'CATATAN-MILIK-A']);

        $tenantB = Tenant::create(['name' => 'Klien B', 'slug' => 'klien-b']);
        $adminB = app(TenantContext::class)->run($tenantB->id, function () {
            $role = Role::create(['name' => 'Pemilik B', 'slug' => 'super-admin', 'is_super_admin' => true]);

            return User::factory()->create(['email' => 'b@klien-b.test', 'role_id' => $role->id]);
        });

        $this->assertSame(0, $this->next(route('admin.adjustments.index'), $adminB)->json('data.adjustments.meta.total'));
        $this->assertStringNotContainsString('Pengirim Milik A', json_encode($this->next(route('admin.returns.index'), $adminB)->json()));
        $this->assertStringNotContainsString('CATATAN-MILIK-A', json_encode($this->next(route('admin.disposals.index', ['tab' => 'riwayat']), $adminB)->json()));
        $this->assertStringNotContainsString('FLT-OLI', json_encode($this->next(route('admin.disposals.index'), $adminB)->json()));
    }

    public function test_blade_pages_still_render(): void
    {
        $this->actingAs($this->admin);

        $this->get(route('admin.adjustments.show', $this->adjustment()))->assertOk();
        $this->get(route('admin.returns.show', $this->returnReceipt()))->assertOk();
        $this->get(route('admin.disposals.show', $this->disposal()))->assertOk()->assertViewMissing('returnOverdue');
        $this->get(route('admin.disposals.index', ['tab' => 'pemasok']))->assertOk()->assertViewMissing('overdueIds');
        $this->get(route('admin.opnames.show', $this->opname()))->assertOk()->assertViewMissing('contributors');
    }
}
