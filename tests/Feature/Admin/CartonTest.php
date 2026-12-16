<?php

namespace Tests\Feature\Admin;

use App\Models\Carton;
use App\Models\Inbound;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Sistem kolian: barang punya isi per koli, penerimaan bisa diisi dalam koli
 * + pcs lepas, stok tetap per pcs, dan setiap koli mendapat kode QR sendiri
 * setelah penerimaan disetujui.
 */
class CartonTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Product $mie;

    protected Product $sabun;

    protected Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();

        $this->mie = Product::create(['sku' => 'MIE-01', 'name' => 'Mie Goreng', 'unit' => 'pcs', 'units_per_carton' => 40, 'min_stock' => 0]);
        $this->sabun = Product::create(['sku' => 'SBN-01', 'name' => 'Sabun Cair', 'unit' => 'botol', 'min_stock' => 0]);
        $this->supplier = Supplier::create(['code' => 'SUP-1', 'name' => 'PT Sumber Makmur', 'is_active' => true]);
    }

    public function test_product_form_saves_units_per_carton(): void
    {
        $this->actingAs($this->admin)->put(route('admin.products.update', $this->sabun), [
            'type' => 'single',
            'sku' => 'SBN-01',
            'name' => 'Sabun Cair',
            'unit' => 'botol',
            'units_per_carton' => 12,
            'min_stock' => 0,
            'is_active' => 1,
        ])->assertSessionHasNoErrors();

        $this->assertSame(12, $this->sabun->refresh()->units_per_carton);

        // Dikosongkan: tidak diterima per koli lagi.
        $this->actingAs($this->admin)->put(route('admin.products.update', $this->sabun), [
            'type' => 'single',
            'sku' => 'SBN-01',
            'name' => 'Sabun Cair',
            'unit' => 'botol',
            'units_per_carton' => '',
            'min_stock' => 0,
            'is_active' => 1,
        ])->assertSessionHasNoErrors();

        $this->assertNull($this->sabun->refresh()->units_per_carton);
    }

    public function test_inbound_in_cartons_counts_pieces_from_the_product_master(): void
    {
        $inbound = $this->storeInbound([
            // Browser mengirim quantity yang salah; server menghitung ulang 3 × 40 + 5.
            ['product_id' => $this->mie->id, 'quantity' => 1, 'carton_quantity' => 3, 'loose_quantity' => 5],
            ['product_id' => $this->sabun->id, 'quantity' => 7],
        ]);

        $mie = $inbound->items->firstWhere('product_id', $this->mie->id);
        $this->assertSame(125, $mie->quantity);
        $this->assertSame(3, $mie->carton_quantity);
        $this->assertSame(40, $mie->units_per_carton);
        $this->assertSame(5, $mie->loose_quantity);

        $sabun = $inbound->items->firstWhere('product_id', $this->sabun->id);
        $this->assertSame(7, $sabun->quantity);
        $this->assertSame(0, $sabun->carton_quantity);
        $this->assertNull($sabun->units_per_carton);
    }

    public function test_cartons_are_rejected_for_a_product_without_units_per_carton(): void
    {
        $this->actingAs($this->admin)->post(route('admin.inbounds.store'), [
            'date' => '2026-12-16',
            'items' => [['product_id' => $this->sabun->id, 'quantity' => 10, 'carton_quantity' => 2]],
        ])->assertSessionHasErrors('items.0.carton_quantity');
    }

    public function test_approving_creates_one_carton_per_box_and_stock_stays_in_pieces(): void
    {
        $inbound = $this->storeInbound([
            ['product_id' => $this->mie->id, 'quantity' => 0, 'carton_quantity' => 3, 'loose_quantity' => 5],
        ]);

        $this->actingAs($this->admin)->post(route('admin.inbounds.submit', $inbound))->assertSessionHasNoErrors();

        $this->assertTrue($inbound->refresh()->isPosted());
        $this->assertSame(125, $this->mie->refresh()->stock);

        $cartons = Carton::orderBy('id')->get();
        $this->assertCount(3, $cartons);
        $this->assertSame([1, 2, 3], $cartons->pluck('sequence')->all());
        $this->assertSame([3, 3, 3], $cartons->pluck('sequence_total')->all());
        $this->assertSame([40, 40, 40], $cartons->pluck('quantity')->all());
        $this->assertSame(3, $cartons->pluck('code')->unique()->count());
        $this->assertStringStartsWith('KL-', $cartons[0]->code);

        $event = $cartons[0]->events()->first();
        $this->assertSame(Carton::EVENT_RECEIVED, $event->type);
        $this->assertTrue($event->reference->is($inbound));
    }

    public function test_codes_keep_counting_across_inbounds(): void
    {
        foreach ([2, 1] as $boxes) {
            $inbound = $this->storeInbound([['product_id' => $this->mie->id, 'quantity' => 0, 'carton_quantity' => $boxes]]);
            $this->actingAs($this->admin)->post(route('admin.inbounds.submit', $inbound));
        }

        $codes = Carton::orderBy('id')->pluck('code')->all();
        $prefix = 'KL-'.now()->format('ym').'-';
        $this->assertSame([$prefix.'000001', $prefix.'000002', $prefix.'000003'], $codes);
    }

    public function test_scanning_a_qr_opens_the_carton_page(): void
    {
        $carton = $this->postedCarton();

        $this->assertSame($carton->id, Carton::findByScan(Carton::scanUrl($carton->code))?->id);
        $this->assertSame($carton->id, Carton::findByScan(strtolower($carton->code))?->id);

        $this->actingAs($this->admin)->get('/k/'.$carton->code)
            ->assertRedirect(url('/app/cartons/detail').'?id='.$carton->id);

        // Scan ke kolom cari di daftar Koli langsung membuka kolinya.
        $this->actingAs($this->admin)->get(route('admin.cartons.index', ['search' => Carton::scanUrl($carton->code)]))
            ->assertRedirect(route('admin.cartons.show', $carton));
    }

    public function test_carton_page_shows_where_it_came_from(): void
    {
        $carton = $this->postedCarton();

        $response = $this->actingAs($this->admin)
            ->withHeader('X-Paketpas-Client', 'next')
            ->getJson(route('admin.cartons.show', $carton))
            ->assertOk();

        $data = $response->json('data.carton');
        $this->assertSame($carton->code, $data['code']);
        $this->assertSame('MIE-01', $data['product']['sku']);
        $this->assertSame('PT Sumber Makmur', $data['inbound']['supplier']['name']);
        $this->assertSame($carton->inbound->code, $data['inbound']['code']);
        $this->assertSame('Diterima', $data['events'][0]['type_label']);
    }

    public function test_opening_and_resealing_records_history_without_touching_stock(): void
    {
        $carton = $this->postedCarton();
        $stock = $this->mie->refresh()->stock;

        $this->actingAs($this->admin)->post(route('admin.cartons.open', $carton))->assertSessionHasNoErrors();
        $this->assertSame(Carton::STATUS_OPENED, $carton->refresh()->status);
        $this->assertNotNull($carton->opened_at);

        $this->actingAs($this->admin)->post(route('admin.cartons.reseal', $carton));
        $this->assertSame(Carton::STATUS_SEALED, $carton->refresh()->status);

        $this->assertSame(['received', 'opened', 'resealed'], $carton->events()->pluck('type')->all());
        $this->assertSame($stock, $this->mie->refresh()->stock);
    }

    public function test_labels_pdf_is_generated_for_an_inbound(): void
    {
        $carton = $this->postedCarton();

        $response = $this->actingAs($this->admin)->get(route('admin.cartons.labels.pdf', ['inbound' => $carton->inbound_id, 'layout' => 'a4-8']));

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('content-type'));
        $this->assertNotNull($carton->refresh()->labels_printed_at);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    protected function storeInbound(array $items): Inbound
    {
        $this->actingAs($this->admin)->post(route('admin.inbounds.store'), [
            'date' => '2026-12-16',
            'supplier_id' => $this->supplier->id,
            'reference' => 'SJ-001',
            'items' => $items,
        ])->assertSessionHasNoErrors();

        return Inbound::latest('id')->with('items')->firstOrFail();
    }

    protected function postedCarton(): Carton
    {
        $inbound = $this->storeInbound([['product_id' => $this->mie->id, 'quantity' => 0, 'carton_quantity' => 2]]);
        $this->actingAs($this->admin)->post(route('admin.inbounds.submit', $inbound));

        return Carton::orderBy('id')->firstOrFail();
    }
}
