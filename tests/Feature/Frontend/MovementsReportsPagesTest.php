<?php

namespace Tests\Feature\Frontend;

use App\Models\Product;
use App\Models\Role;
use App\Models\StockMovement;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Data yang dibaca halaman Mutasi Stok dan Laporan di tampilan Next.js
 * (frontend/src/app/movements, frontend/src/app/reports).
 */
class MovementsReportsPagesTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();

        $this->product = Product::create(['sku' => 'KAOS', 'name' => 'Kaos', 'unit' => 'pcs', 'min_stock' => 5]);
        $this->product->forceFill(['stock' => 4])->save();
        StockMovement::create(['product_id' => $this->product->id, 'type' => 'in', 'bucket' => 'good', 'quantity' => 10, 'balance_after' => 10, 'description' => 'Awal']);
        StockMovement::create(['product_id' => $this->product->id, 'type' => 'out', 'bucket' => 'good', 'quantity' => 6, 'balance_after' => 4, 'description' => 'Kirim']);
    }

    protected function next(string $uri, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->admin)->getJson($uri, ['X-Paketpas-Client' => 'next']);
    }

    protected function staff(): User
    {
        $staff = User::factory()->create();
        $staff->forceFill(['role_id' => Role::where('slug', 'staff-gudang')->value('id')])->save();

        return $staff;
    }

    public function test_movements_send_range_and_daily_flow(): void
    {
        $today = now()->toDateString();
        $from = now()->subDays(6)->toDateString();

        $response = $this->next(route('admin.movements.index', ['from' => $from, 'to' => $today]))
            ->assertOk()
            ->assertJsonPath('view', 'admin.movements.index')
            ->assertJsonPath('data.range.from', $from)
            ->assertJsonPath('data.range.to', $today)
            ->assertJsonPath('data.range.all', false)
            ->assertJsonCount(7, 'data.daily')
            ->assertJsonStructure(['data' => [
                'movements' => ['data' => [['id', 'quantity', 'balance_after', 'is_incoming', 'bucket_label', 'source_label', 'product']], 'meta'],
                'summary', 'sources', 'products',
            ]]);

        $last = collect($response->json('data.daily'))->last();
        $this->assertSame(['day' => $today, 'incoming' => 10, 'outgoing' => 6], $last);
    }

    public function test_movements_for_all_dates_skip_the_daily_chart(): void
    {
        $this->next(route('admin.movements.index', ['range' => 'semua']))
            ->assertOk()
            ->assertJsonPath('data.range.all', true)
            ->assertJsonPath('data.daily', []);
    }

    public function test_blade_movements_page_has_no_next_extras(): void
    {
        $this->actingAs($this->admin)->get(route('admin.movements.index'))
            ->assertOk()
            ->assertViewMissing('daily');
    }

    public function test_stock_report_sends_computed_rows_and_options(): void
    {
        $this->next(route('admin.reports.stock', ['range' => 'semua']))
            ->assertOk()
            ->assertJsonPath('view', 'admin.reports.stock')
            ->assertJsonPath('data.computed.0.sku', 'KAOS')
            ->assertJsonPath('data.computed.0.outgoing', 6)
            ->assertJsonStructure(['data' => [
                'computed' => [['id', 'sku', 'name', 'opening', 'incoming', 'outgoing', 'closing', 'per_day', 'share', 'share_label', 'cover_label', 'urgency_badge', 'movement_badge', 'frequency']],
                'options' => ['views', 'sorts', 'class_labels', 'rule_label', 'period_label', 'from', 'to'],
            ]]);
    }

    public function test_restock_report_sends_computed_rows_and_options(): void
    {
        $this->next(route('admin.reports.restock', ['view' => 'semua']))
            ->assertOk()
            ->assertJsonPath('view', 'admin.reports.restock')
            ->assertJsonPath('data.computed.0.sku', 'KAOS')
            ->assertJsonStructure(['data' => [
                'computed' => [['id', 'sku', 'stock', 'committed', 'available', 'min_stock', 'per_day', 'suggested', 'needs_restock', 'is_out_of_stock', 'reason', 'cover_label', 'urgency_badge', 'movement_badge']],
                'options' => ['views', 'sorts', 'threshold_label', 'period_label', 'days', 'from', 'to'],
            ]]);
    }

    public function test_blade_reports_still_render_row_objects(): void
    {
        $this->actingAs($this->admin)->get(route('admin.reports.stock'))->assertOk()->assertViewMissing('computed');
        $this->actingAs($this->admin)->get(route('admin.reports.restock'))->assertOk()->assertViewMissing('computed');
    }

    public function test_owner_report_tabs_answer_json(): void
    {
        foreach (['penjualan' => 'periods', 'laba' => 'rows', 'kirim' => 'days', 'barang' => 'best', 'retur' => 'reasons', 'stok' => 'buckets', 'tim' => 'daily'] as $tab => $key) {
            $this->next(route('admin.reports.owner', ['tab' => $tab]))
                ->assertOk()
                ->assertJsonPath('data.tab', $tab)
                ->assertJsonStructure(['data' => ['tabs', 'range', 'data' => [$key]]]);
        }
    }

    public function test_staff_without_owner_permission_gets_403_json(): void
    {
        $staff = $this->staff();

        $this->next(route('admin.reports.owner'), $staff)->assertForbidden();
        $this->next(route('admin.reports.stock'), $staff)->assertOk();
        $this->next(route('admin.movements.index'), $staff)->assertOk();
    }
}
