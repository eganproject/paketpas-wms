<?php

namespace Tests\Feature\Manufacturing;

use App\Models\Account;
use App\Models\JournalLine;
use App\Models\Material;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

abstract class ManufacturingTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $this->actingAs($this->admin);
    }

    protected function material(string $name = 'Kain Katun', string $unit = 'm'): Material
    {
        return Material::create(['code' => Material::nextCode(), 'name' => $name, 'unit' => $unit]);
    }

    protected function product(string $sku = 'DRESS-01', ?float $cost = null, int $stock = 0): Product
    {
        $product = Product::create(['sku' => $sku, 'name' => "Dress {$sku}", 'unit' => 'pcs', 'cost' => $cost]);
        $product->forceFill(['stock' => $stock])->save();

        return $product;
    }

    protected function supplier(): Supplier
    {
        return Supplier::create(['code' => Supplier::nextCode(), 'name' => 'PT Tekstil Jaya']);
    }

    /** Stok awal bahan lewat Penyesuaian Bahan. */
    protected function openingStock(Material $material, float $quantity, float $cost): void
    {
        $this->post(route('admin.material-adjustments.store'), [
            'date' => today()->toDateString(),
            'reason' => 'opening',
            'items' => [['material_id' => $material->id, 'direction' => 'in', 'quantity' => $quantity, 'unit_cost' => $cost]],
        ])->assertSessionHasNoErrors()->assertRedirect();
    }

    /** Saldo akun (positif = saldo normal) dari semua jurnal. */
    protected function balance(string $systemKey): float
    {
        $account = Account::where('system_key', $systemKey)->first();

        if (! $account) {
            return 0.0;
        }

        $debit = JournalLine::where('account_id', $account->id)->sum('debit');
        $credit = JournalLine::where('account_id', $account->id)->sum('credit');

        return round($account->isDebitNormal() ? $debit - $credit : $credit - $debit, 2);
    }

    protected function assertJournalsBalanced(): void
    {
        $this->assertEqualsWithDelta(
            (float) JournalLine::sum('debit'),
            (float) JournalLine::sum('credit'),
            0.001,
            'Total debit dan kredit semua jurnal harus sama.',
        );
    }
}
