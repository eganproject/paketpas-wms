<?php

namespace Tests\Feature\Admin;

use App\Models\Inbound;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tombol yang langsung mengubah stok atau tidak bisa dibatalkan meminta
 * konfirmasi lewat dialog bersama (data-confirm). Tombol yang hanya
 * mengajukan persetujuan tidak perlu ditanya lagi.
 */
class ConfirmationDialogTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
    }

    public function test_the_layout_carries_the_shared_confirmation_dialog(): void
    {
        $this->actingAs($this->admin)->get(route('admin.suppliers.index'))
            ->assertOk()
            ->assertSee('data-confirm-dialog', false);
    }

    public function test_approving_an_inbound_directly_asks_for_confirmation(): void
    {
        $inbound = $this->draftInbound();

        $this->actingAs($this->admin)->get(route('admin.inbounds.show', $inbound))
            ->assertOk()
            ->assertSee('Setujui &amp; Tambah Stok', false)
            ->assertSee('data-confirm="Setujui barang masuk ini?"', false);
    }

    public function test_submitting_for_approval_does_not_ask_again(): void
    {
        $role = Role::create(['name' => 'Admin Gudang', 'slug' => 'admin-gudang']);
        $role->permissions()->sync(Permission::whereIn('slug', ['inbounds.view', 'inbounds.post'])->pluck('id'));
        $clerk = User::factory()->create(['role_id' => $role->id]);

        $this->actingAs($clerk)->get(route('admin.inbounds.show', $this->draftInbound()))
            ->assertOk()
            ->assertSee('Ajukan Persetujuan')
            ->assertDontSee('data-confirm="Setujui barang masuk ini?"', false);
    }

    protected function draftInbound(): Inbound
    {
        $supplier = Supplier::create(['name' => 'PT Sumber Rejeki', 'code' => 'SUP-1']);

        return Inbound::create([
            'code' => Inbound::nextCode(),
            'date' => now()->toDateString(),
            'supplier_id' => $supplier->id,
            'reference' => 'SJ-1',
            'status' => Inbound::STATUS_DRAFT,
            'user_id' => $this->admin->id,
        ]);
    }
}
