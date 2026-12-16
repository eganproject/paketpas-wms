<?php

namespace Tests\Feature\Audit;

use App\Models\Product;
use App\Models\ShipmentOrder;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Audit web & Android (November 2026).
 */
class AuditNov2026Test extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();

        Product::create(['sku' => 'FLT-OLI-STD', 'name' => 'Filter Oli', 'unit' => 'pcs']);
    }



    public function test_a_waybill_without_items_is_not_opened_at_packing(): void
    {
        ShipmentOrder::create([
            'tracking_number' => 'SPXKOSONG',
            'order_number' => 'INV-KOSONG',
            'marketplace' => 'TikTok Shop',
        ]);

        $this->actingAs($this->admin)
            ->postJson(route('admin.outbounds.marketplace.store'), ['code' => 'SPXKOSONG'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.code.0', 'Resi ini tidak berisi barang · periksa pesanannya di marketplace');

        $this->assertDatabaseCount('outbounds', 0);
    }

}
