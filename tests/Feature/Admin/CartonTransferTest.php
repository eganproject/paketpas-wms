<?php

namespace Tests\Feature\Admin;

use App\Models\Carton;
use App\Models\Inbound;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Koli + multi gudang: koli lahir di gudang penerimaannya, dan scan koli di
 * pindah stok memindahkan koli itu ke gudang tujuan beserta riwayatnya.
 */
class CartonTransferTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Product $mie;

    protected Warehouse $main;

    protected Warehouse $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();

        $this->main = Warehouse::default();
        $this->branch = Warehouse::create(['code' => 'SBY', 'name' => 'Gudang Surabaya']);
        $this->mie = Product::create(['sku' => 'MIE-01', 'name' => 'Mie Goreng', 'unit' => 'pcs', 'units_per_carton' => 40, 'min_stock' => 0]);
    }

    public function test_cartons_start_in_the_inbound_warehouse(): void
    {
        $this->receive($this->branch, 2);

        $this->assertSame([$this->branch->id, $this->branch->id], Carton::pluck('warehouse_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_scanning_a_carton_on_a_transfer_moves_it_and_records_history(): void
    {
        $this->receive($this->main, 3);
        [$first, $second] = Carton::orderBy('id')->take(2)->get()->all();

        // Lookup dari layar scan.
        $this->actingAs($this->admin)
            ->withHeader('X-Paketpas-Client', 'next')
            ->getJson(route('admin.transfers.carton', ['code' => Carton::scanUrl($first->code), 'from' => $this->main->id]))
            ->assertOk()
            ->assertJsonPath('data.carton.id', $first->id);
        $this->flushHeaders();

        $this->actingAs($this->admin)->post(route('admin.transfers.store'), [
            'date' => now()->toDateString(),
            'from_warehouse_id' => $this->main->id,
            'to_warehouse_id' => $this->branch->id,
            'items' => [['product_id' => $this->mie->id, 'quantity' => 85]],
            'cartons' => [$first->id, $second->id],
            'post' => 1,
        ])->assertSessionHasNoErrors();

        $transfer = StockTransfer::sole();
        $this->assertTrue($transfer->isPosted());
        $this->assertSame(85, (int) WarehouseStock::goodIn($this->branch->id, [$this->mie->id])[$this->mie->id]);

        $this->assertSame($this->branch->id, (int) $first->refresh()->warehouse_id);
        $this->assertSame($this->branch->id, (int) $second->refresh()->warehouse_id);
        $this->assertSame($this->main->id, (int) Carton::orderByDesc('id')->first()->warehouse_id);

        $event = $first->events()->where('type', Carton::EVENT_TRANSFERRED)->sole();
        $this->assertTrue($event->reference->is($transfer));
        $this->assertSame(['from_warehouse_id' => $this->main->id, 'to_warehouse_id' => $this->branch->id], $event->meta);
    }

    public function test_a_carton_from_another_warehouse_is_refused(): void
    {
        $this->receive($this->branch, 1);
        $carton = Carton::sole();

        $this->actingAs($this->admin)
            ->withHeader('X-Paketpas-Client', 'next')
            ->getJson(route('admin.transfers.carton', ['code' => $carton->code, 'from' => $this->main->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');
        $this->flushHeaders();

        $this->receive($this->main, 1);

        $this->actingAs($this->admin)->post(route('admin.transfers.store'), [
            'date' => now()->toDateString(),
            'from_warehouse_id' => $this->main->id,
            'to_warehouse_id' => $this->branch->id,
            'items' => [['product_id' => $this->mie->id, 'quantity' => 40]],
            'cartons' => [$carton->id],
        ])->assertSessionHasErrors('cartons');
    }

    public function test_line_quantity_must_cover_the_scanned_cartons(): void
    {
        $this->receive($this->main, 2);

        $this->actingAs($this->admin)->post(route('admin.transfers.store'), [
            'date' => now()->toDateString(),
            'from_warehouse_id' => $this->main->id,
            'to_warehouse_id' => $this->branch->id,
            'items' => [['product_id' => $this->mie->id, 'quantity' => 50]],
            'cartons' => Carton::pluck('id')->all(),
        ])->assertSessionHasErrors('cartons');
    }

    public function test_a_carton_opened_after_the_draft_blocks_posting(): void
    {
        $this->receive($this->main, 1);
        $carton = Carton::sole();

        $this->actingAs($this->admin)->post(route('admin.transfers.store'), [
            'date' => now()->toDateString(),
            'from_warehouse_id' => $this->main->id,
            'to_warehouse_id' => $this->branch->id,
            'items' => [['product_id' => $this->mie->id, 'quantity' => 40]],
            'cartons' => [$carton->id],
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->post(route('admin.cartons.open', $carton));

        $transfer = StockTransfer::sole();
        $this->actingAs($this->admin)->post(route('admin.transfers.post', $transfer))->assertSessionHasErrors('cartons');

        $this->assertTrue($transfer->refresh()->isDraft());
        $this->assertSame(40, (int) WarehouseStock::goodIn($this->main->id, [$this->mie->id])[$this->mie->id]);
    }

    protected function receive(Warehouse $warehouse, int $boxes): void
    {
        $this->actingAs($this->admin)->post(route('admin.inbounds.store'), [
            'date' => now()->toDateString(),
            'warehouse_id' => $warehouse->id,
            'items' => [['product_id' => $this->mie->id, 'quantity' => 0, 'carton_quantity' => $boxes]],
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->post(route('admin.inbounds.submit', Inbound::latest('id')->first()))->assertSessionHasNoErrors();
    }
}
