<?php

namespace Tests\Feature\Channels\Allocation;

use App\Channels\StockAllocator;
use App\Jobs\Channels\PushChannelStock;
use App\Models\AppSetting;
use App\Models\ChannelAccount;
use App\Models\ChannelStockAllocation;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Channels\InteractsWithChannels;
use Tests\TestCase;

class AllocationPagesTest extends TestCase
{
    use InteractsWithChannels;
    use RefreshDatabase;

    private User $admin;

    private User $staff;

    private ChannelAccount $shop;

    private Tenant $tenantB;

    private ChannelAccount $shopB;

    private ChannelStockAllocation $allocationB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeChannel();
        // Kirim stok & tarik dana hanya jalan bila saklar utama menyala.
        config(['channels.sync_enabled' => true]);
        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $this->staff = User::factory()->create(['role_id' => Role::where('slug', 'staff-gudang')->value('id')]);
        $this->shop = $this->account('SHOP-A', ['name' => 'Toko Alfa', 'stock_push_enabled' => true]);
        $this->product('KAOS', 40);

        $this->tenantB = $this->makeTenant('klien-b');
        [$this->shopB, $this->allocationB] = $this->as($this->tenantB, function () {
            $shop = $this->account('SHOP-B', ['name' => 'Toko Beta', 'stock_push_enabled' => true]);
            $product = $this->product('RAHASIA-B', 5);

            return [$shop, ChannelStockAllocation::create(['channel_account_id' => $shop->id, 'product_id' => $product->id, 'mode' => 'fixed', 'value' => 3])];
        });

        app(TenantContext::class)->setFallback(null);
    }

    public function test_viewing_needs_channel_permission_and_changing_needs_update_permission(): void
    {
        $this->actingAs($this->staff)->get(route('admin.channels.allocations.index'))->assertForbidden();
        $this->actingAs($this->staff)->put(route('admin.channels.allocations.remainder'), ['remainder' => 'split'])->assertForbidden();

        $this->actingAs($this->admin)->get(route('admin.channels.allocations.index', ['sku' => 'KAOS']))
            ->assertOk()->assertSee('Toko Alfa')->assertSee('data-allocation-preview', false)
            ->assertDontSee('Toko Beta')->assertDontSee('RAHASIA-B');
    }

    public function test_saving_a_share_stores_it_and_repushes_stock(): void
    {
        Queue::fake();

        $this->actingAs($this->admin)
            ->put(route('admin.channels.allocations.account', $this->shop), ['mode' => 'percent', 'value' => 40])
            ->assertSessionHasNoErrors();
        $this->assertSame(['percent', 40], [$this->shop->refresh()->stock_allocation_mode, $this->shop->stock_allocation_value]);
        Queue::assertPushed(PushChannelStock::class, fn ($job) => $job->accountId === $this->shop->id && $job->trigger === 'allocation');

        $this->actingAs($this->admin)
            ->put(route('admin.channels.allocations.account', $this->shop), ['mode' => 'percent', 'value' => 150])
            ->assertSessionHasErrors('value');

        $this->actingAs($this->admin)->put(route('admin.channels.allocations.remainder'), ['remainder' => 'split'])->assertSessionHasNoErrors();
        $this->assertSame(StockAllocator::REMAINDER_SPLIT, $this->as(1, fn () => app(StockAllocator::class)->remainderRule()));
        $this->assertNull($this->as($this->tenantB, fn () => AppSetting::get(StockAllocator::SETTING)));
    }

    public function test_sku_overrides_reject_bundles_and_other_tenants_shops(): void
    {
        $this->as(1, fn () => $this->bundle('PAKET', ['KAOS' => 2]));

        $this->actingAs($this->admin)->post(route('admin.channels.allocations.overrides.store'), [
            'channel_account_id' => $this->shop->id, 'sku' => 'PAKET', 'mode' => 'fixed', 'value' => 5,
        ])->assertSessionHasErrors('sku');

        $this->actingAs($this->admin)->post(route('admin.channels.allocations.overrides.store'), [
            'channel_account_id' => $this->shopB->id, 'sku' => 'KAOS', 'mode' => 'fixed', 'value' => 5,
        ])->assertSessionHasErrors('channel_account_id');

        $this->actingAs($this->admin)->post(route('admin.channels.allocations.overrides.store'), [
            'channel_account_id' => $this->shop->id, 'sku' => 'KAOS', 'mode' => 'fixed', 'value' => 5,
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->as(1, fn () => ChannelStockAllocation::count()));
    }

    public function test_other_tenants_records_cannot_be_changed(): void
    {
        $this->actingAs($this->admin)->put(route('admin.channels.allocations.account', $this->shopB), ['mode' => 'fixed', 'value' => 1])->assertNotFound();
        $this->actingAs($this->admin)->delete(route('admin.channels.allocations.overrides.destroy', $this->allocationB))->assertNotFound();

        $this->assertNull($this->as($this->tenantB, fn () => $this->shopB->refresh()->stock_allocation_mode));
        $this->assertSame(1, $this->as($this->tenantB, fn () => ChannelStockAllocation::count()));
    }
}
