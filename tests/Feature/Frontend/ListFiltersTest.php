<?php

namespace Tests\Feature\Frontend;

use App\Models\Account;
use App\Models\Bom;
use App\Models\ChannelAccount;
use App\Models\ChannelOrder;
use App\Models\ChannelReturn;
use App\Models\ChannelSyncRun;
use App\Models\Inbound;
use App\Models\JournalEntry;
use App\Models\Material;
use App\Models\MaterialAdjustment;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\PurchaseBill;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Saringan baru di halaman daftar (FilterBar di tampilan Next.js): setiap
 * parameter alamat benar-benar menyaring di server.
 */
class ListFiltersTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $this->travelTo(now()->setDate(2026, 12, 16)->setTime(10, 0));
    }

    private function next(string $route, array $query = []): TestResponse
    {
        return $this->actingAs($this->admin)
            ->getJson(route($route, $query), ['X-Paketpas-Client' => 'next'])
            ->assertOk();
    }

    /** @return array<int, string> */
    private function codes(TestResponse $response, string $key, string $field = 'code'): array
    {
        return collect($response->json("data.{$key}.data"))->pluck($field)->sort()->values()->all();
    }

    public function test_purchase_orders_and_bills_filter_by_date_and_due_date(): void
    {
        $supplier = Supplier::create(['code' => 'SUP-1', 'name' => 'Pemasok']);
        PurchaseOrder::forceCreate(['code' => 'PO-OLD', 'supplier_id' => $supplier->id, 'date' => '2026-11-01', 'status' => 'draft']);
        PurchaseOrder::forceCreate(['code' => 'PO-NEW', 'supplier_id' => $supplier->id, 'date' => '2026-12-10', 'status' => 'draft']);
        $this->assertSame(['PO-NEW'], $this->codes($this->next('admin.purchase-orders.index', ['from' => '2026-12-01', 'to' => '2026-12-31']), 'orders'));

        PurchaseBill::forceCreate(['code' => 'BILL-A', 'supplier_id' => $supplier->id, 'date' => '2026-11-01', 'due_date' => '2026-12-20', 'status' => 'unpaid', 'total' => 100]);
        PurchaseBill::forceCreate(['code' => 'BILL-B', 'supplier_id' => $supplier->id, 'date' => '2026-12-05', 'due_date' => '2027-01-05', 'status' => 'unpaid', 'total' => 100]);
        $this->assertSame(['BILL-B'], $this->codes($this->next('admin.purchase-bills.index', ['from' => '2026-12-01']), 'bills'));
        $this->assertSame(['BILL-A'], $this->codes($this->next('admin.purchase-bills.index', ['due_from' => '2026-12-15', 'due_to' => '2026-12-31']), 'bills'));
    }

    public function test_production_orders_filter_late_and_material_adjustments_by_date(): void
    {
        ProductionOrder::forceCreate(['code' => 'PRD-LATE', 'date' => '2026-12-01', 'target_date' => '2026-12-10', 'status' => ProductionOrder::STATUS_IN_PROGRESS]);
        ProductionOrder::forceCreate(['code' => 'PRD-OK', 'date' => '2026-12-01', 'target_date' => '2026-12-30', 'status' => ProductionOrder::STATUS_IN_PROGRESS]);
        ProductionOrder::forceCreate(['code' => 'PRD-DONE', 'date' => '2026-12-01', 'target_date' => '2026-12-05', 'status' => ProductionOrder::STATUS_COMPLETED]);
        $this->assertSame(['PRD-LATE'], $this->codes($this->next('admin.production-orders.index', ['late' => 1]), 'orders'));

        MaterialAdjustment::forceCreate(['code' => 'MA-1', 'date' => '2026-11-01', 'reason' => 'opening']);
        MaterialAdjustment::forceCreate(['code' => 'MA-2', 'date' => '2026-12-15', 'reason' => 'opening']);
        $this->assertSame(['MA-2'], $this->codes($this->next('admin.material-adjustments.index', ['from' => '2026-12-01']), 'adjustments'));
    }

    public function test_boms_filter_by_material_used(): void
    {
        $fabric = Material::create(['code' => 'BHN-1', 'name' => 'Kain', 'unit' => 'm']);
        $thread = Material::create(['code' => 'BHN-2', 'name' => 'Benang', 'unit' => 'roll']);
        $dress = Product::create(['sku' => 'DRESS', 'name' => 'Dress', 'unit' => 'pcs']);
        $shirt = Product::create(['sku' => 'SHIRT', 'name' => 'Kemeja', 'unit' => 'pcs']);
        Bom::create(['product_id' => $dress->id, 'output_quantity' => 1])->items()->create(['material_id' => $fabric->id, 'quantity' => 2]);
        Bom::create(['product_id' => $shirt->id, 'output_quantity' => 1])->items()->create(['material_id' => $thread->id, 'quantity' => 1]);

        $response = $this->next('admin.boms.index', ['material' => $fabric->id]);
        $this->assertSame(['DRESS'], collect($response->json('data.boms.data'))->pluck('product.sku')->all());
        $this->assertNotEmpty($response->json('data.materials'));
    }

    public function test_journals_filter_by_source_and_account(): void
    {
        $cash = Account::create(['code' => '1-1001', 'name' => 'Kas', 'type' => 'asset']);
        $other = Account::create(['code' => '6-1001', 'name' => 'Beban', 'type' => 'expense']);
        $manual = JournalEntry::create(['code' => 'JU-1', 'date' => '2026-12-10', 'description' => 'Manual', 'is_manual' => true, 'total' => 10]);
        $manual->lines()->create(['account_id' => $cash->id, 'date' => '2026-12-10', 'debit' => 10, 'credit' => 0]);
        $auto = JournalEntry::create(['code' => 'JO-1', 'date' => '2026-12-10', 'description' => 'Tagihan', 'source_type' => PurchaseBill::class, 'source_id' => 1, 'is_manual' => false, 'total' => 10]);
        $auto->lines()->create(['account_id' => $other->id, 'date' => '2026-12-10', 'debit' => 10, 'credit' => 0]);

        $this->assertSame(['JO-1'], $this->codes($this->next('admin.journals.index', ['source' => 'purchase-bill']), 'journals'));
        $this->assertSame(['JU-1'], $this->codes($this->next('admin.journals.index', ['account' => $cash->id]), 'journals'));
        $sources = $this->next('admin.journals.index')->json('data.sources');
        $this->assertContains(['value' => 'purchase-bill', 'label' => 'Tagihan Pemasok'], $sources);
    }

    public function test_approvals_filter_by_number_submitter_and_count_per_type(): void
    {
        $other = User::factory()->create(['role_id' => $this->admin->role_id]);
        $a = Inbound::create(['code' => 'IN-AAA', 'date' => now(), 'status' => Inbound::STATUS_DRAFT]);
        $b = Inbound::create(['code' => 'IN-BBB', 'date' => now(), 'status' => Inbound::STATUS_DRAFT]);
        $a->forceFill(['status' => Inbound::STATUS_PENDING, 'submitted_by' => $this->admin->id, 'submitted_at' => now()])->save();
        $b->forceFill(['status' => Inbound::STATUS_PENDING, 'submitted_by' => $other->id, 'submitted_at' => now()->subDays(10)])->save();

        $all = $this->next('admin.approvals.index');
        $this->assertSame(2, $all->json('data.counts.inbound'));
        $this->assertCount(2, $all->json('data.submitters'));

        $this->assertSame(1, $this->next('admin.approvals.index', ['search' => 'AAA'])->json('data.counts.inbound'));
        $this->assertSame(1, $this->next('admin.approvals.index', ['submitter' => $other->id])->json('data.total'));
        $this->assertSame(1, $this->next('admin.approvals.index', ['from' => now()->subDay()->toDateString()])->json('data.total'));
    }

    public function test_channel_pages_filter_by_date(): void
    {
        $account = ChannelAccount::create(['channel' => 'shopee', 'environment' => 'sandbox', 'external_shop_id' => 'S1', 'name' => 'Toko A', 'status' => 'active']);
        ChannelOrder::create(['channel_account_id' => $account->id, 'external_order_id' => 'OLD', 'status' => 'pending', 'ordered_at' => '2026-11-01 10:00']);
        ChannelOrder::create(['channel_account_id' => $account->id, 'external_order_id' => 'NEW', 'status' => 'pending', 'ordered_at' => '2026-12-15 10:00']);
        $this->assertSame(['NEW'], $this->codes($this->next('admin.channels.orders.index', ['from' => '2026-12-01', 'to' => '2026-12-16']), 'orders', 'external_order_id'));

        ChannelReturn::create(['channel_account_id' => $account->id, 'external_return_id' => 'R-OLD', 'external_order_id' => 'OLD', 'status' => 'requested', 'external_created_at' => '2026-11-02 10:00']);
        ChannelReturn::create(['channel_account_id' => $account->id, 'external_return_id' => 'R-NEW', 'external_order_id' => 'NEW', 'status' => 'requested', 'external_created_at' => '2026-12-15 10:00']);
        $this->assertSame(['R-NEW'], $this->codes($this->next('admin.channels.returns.index', ['from' => '2026-12-01']), 'returns', 'external_return_id'));

        ChannelSyncRun::create(['channel_account_id' => $account->id, 'operation' => 'stock_push', 'trigger' => 'manual', 'status' => 'success', 'started_at' => '2026-11-01 10:00']);
        ChannelSyncRun::create(['channel_account_id' => $account->id, 'operation' => 'order_pull', 'trigger' => 'manual', 'status' => 'success', 'started_at' => '2026-12-15 10:00']);
        $this->assertSame(['order_pull'], $this->codes($this->next('admin.channels.logs.index', ['from' => '2026-12-01']), 'runs', 'operation'));

        $this->actingAs($this->admin)->getJson(route('admin.channels.orders.index', ['from' => 'bukan-tanggal']), ['X-Paketpas-Client' => 'next'])->assertUnprocessable();
    }
}
