<?php

namespace Tests\Feature\Channels\Pricing;

use App\Jobs\Channels\PushChannelPrices;
use App\Models\ChannelAccount;
use App\Models\ChannelListing;
use App\Models\ChannelPriceChange;
use App\Models\ChannelPriceOverride;
use App\Models\ChannelPriceRule;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Channels\InteractsWithChannels;
use Tests\TestCase;

/**
 * Halaman Harga per Toko: izin, HPP tersembunyi, riwayat, saklar kirim
 * harga, pratinjau, dan isolasi antar klien.
 */
class ChannelPricePagesTest extends TestCase
{
    use InteractsWithChannels;
    use RefreshDatabase;

    private User $adminA;

    private User $staffA;

    private User $pricerA;

    private User $adminB;

    private Tenant $tenantB;

    private ChannelAccount $shopA;

    private ChannelAccount $shopB;

    private Product $kaos;

    private Product $productB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeChannel();
        $this->seed(RolePermissionSeeder::class);

        $this->adminA = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $this->staffA = User::factory()->create(['role_id' => Role::where('slug', 'staff-gudang')->value('id')]);
        // Pengatur harga: boleh melihat & mengubah harga, tetapi tidak boleh melihat HPP.
        $pricer = Role::create(['name' => 'Pengatur Harga', 'slug' => 'pengatur-harga', 'is_super_admin' => false]);
        $pricer->permissions()->sync(Permission::whereIn('slug', ['prices.view', 'prices.update'])->pluck('id'));
        $this->pricerA = User::factory()->create(['role_id' => $pricer->id]);

        $this->shopA = $this->account('SHOP-A', ['name' => 'Toko Alfa']);
        $this->kaos = $this->product('KAOS-1', 0, ['name' => 'Kaos Polos', 'cost' => 43210]);
        $this->kaos->forceFill(['base_price' => 65000])->save();
        ChannelListing::create([
            'channel_account_id' => $this->shopA->id, 'external_product_id' => 'P-1',
            'title' => 'Kaos Polos Shopee', 'product_id' => $this->kaos->id, 'match_type' => 'manual',
        ]);

        $this->tenantB = $this->makeTenant('klien-b');
        [$this->adminB, $this->shopB, $this->productB] = $this->as($this->tenantB, function () {
            $role = Role::create(['name' => 'Pemilik B', 'slug' => 'super-admin', 'is_super_admin' => true]);
            $product = $this->product('KAOS-B', 0, ['cost' => 99999]);
            $product->forceFill(['base_price' => 150000])->save();

            return [
                User::factory()->create(['email' => 'admin@klien-b.test', 'role_id' => $role->id]),
                $this->account('SHOP-B', ['name' => 'Toko Beta']),
                $product,
            ];
        });

        app(TenantContext::class)->setFallback(null);
    }

    public function test_the_page_needs_the_price_permission(): void
    {
        $this->actingAs($this->staffA)->get(route('admin.channels.prices.index'))->assertForbidden();
        $this->actingAs($this->staffA)->put(route('admin.channels.prices.base'), ['base' => [$this->kaos->id => 1]])->assertForbidden();
        $this->actingAs($this->adminA)->get(route('admin.channels.prices.index'))->assertOk()->assertSee('Kaos Polos');
    }

    public function test_cost_and_floor_are_visible_only_with_the_cost_permission(): void
    {
        $this->actingAs($this->adminA)->get(route('admin.channels.prices.index'))
            ->assertOk()->assertSee('data-cost-column', false)->assertSee('43.210');

        $this->actingAs($this->pricerA)->get(route('admin.channels.prices.index'))
            ->assertOk()
            ->assertSee('Kaos Polos')
            ->assertSee('65.000')
            ->assertDontSee('data-cost-column', false)
            ->assertDontSee('data-floor', false)
            ->assertDontSee('43.210')
            ->assertDontSee('43210');
    }

    public function test_held_prices_do_not_reveal_cost_to_users_without_the_cost_permission(): void
    {
        $this->as(1, fn () => $this->kaos->forceFill(['base_price' => 40000])->save());

        $this->actingAs($this->pricerA)->get(route('admin.channels.prices.index'))
            ->assertOk()->assertSee('Ditahan')->assertSee('batas bawah')
            ->assertDontSee('43.210')->assertDontSee('43210');

        $this->actingAs($this->pricerA)
            ->put(route('admin.channels.prices.base'), ['account' => $this->shopA->id, 'base' => [$this->kaos->id => 41000]])
            ->assertSessionHas('error', fn (string $m) => str_contains($m, 'batas bawah') && ! str_contains($m, '43'));
    }

    public function test_base_price_changes_are_logged_with_who_and_when(): void
    {
        $this->travelTo(now()->setTime(10, 30));

        $this->actingAs($this->pricerA)
            ->put(route('admin.channels.prices.base'), ['base' => [$this->kaos->id => 70000]])
            ->assertSessionHasNoErrors()->assertSessionHas('success', '1 harga dasar diubah.');

        $change = $this->as(1, fn () => ChannelPriceChange::sole());
        $this->assertSame('base_price', $change->field);
        $this->assertSame('65000', $change->old_value);
        $this->assertSame('70000', $change->new_value);
        $this->assertSame($this->pricerA->id, $change->user_id);
        $this->assertSame($this->kaos->id, $change->product_id);
        $this->assertTrue($change->created_at->eq(now()));

        // Simpan ulang tanpa perubahan tidak menambah riwayat.
        $this->actingAs($this->pricerA)->put(route('admin.channels.prices.base'), ['base' => [$this->kaos->id => 70000]]);
        $this->assertSame(1, $this->as(1, fn () => ChannelPriceChange::count()));

        $this->actingAs($this->adminA)->get(route('admin.channels.prices.index'))
            ->assertSee('Harga dasar')->assertSee($this->pricerA->name);
    }

    public function test_store_overrides_are_saved_cleared_and_logged(): void
    {
        $this->actingAs($this->adminA)
            ->put(route('admin.channels.prices.overrides', $this->shopA), ['override' => [$this->kaos->id => 59900]])
            ->assertSessionHasNoErrors();
        $this->assertSame('59900.00', $this->as(1, fn () => ChannelPriceOverride::sole()->price));

        $this->actingAs($this->adminA)
            ->put(route('admin.channels.prices.overrides', $this->shopA), ['override' => [$this->kaos->id => '']])
            ->assertSessionHasNoErrors();
        $this->assertSame(0, $this->as(1, fn () => ChannelPriceOverride::count()));

        $changes = $this->as(1, fn () => ChannelPriceChange::orderBy('id')->get());
        $this->assertSame([['override', null, '59900'], ['override', '59900', null]],
            $changes->map(fn ($c) => [$c->field, $c->old_value, $c->new_value])->all());
        $this->assertSame($this->shopA->id, $changes[0]->channel_account_id);
    }

    public function test_rules_are_saved_per_scope_logged_and_deleted(): void
    {
        $scope = 'account:'.$this->shopA->id;
        $rule = ['scope' => $scope, 'markup_percent' => 12.5, 'markup_amount' => 1000, 'rounding_step' => 500, 'rounding_mode' => 'up', 'min_margin_percent' => 15];

        $this->actingAs($this->adminA)->put(route('admin.channels.prices.rules.update'), $rule)->assertSessionHasNoErrors();

        $saved = $this->as(1, fn () => ChannelPriceRule::sole());
        $this->assertSame($this->shopA->id, $saved->channel_account_id);
        $this->assertSame('fake', $saved->channel);
        $this->assertSame(5, $this->as(1, fn () => ChannelPriceChange::count()));

        // 65000 × 1,125 + 1000 = 74125 → kelipatan 500 ke atas = 74500.
        $this->actingAs($this->adminA)->get(route('admin.channels.prices.index'))->assertSee('74.500')->assertSee('aturan toko');

        $this->actingAs($this->adminA)->delete(route('admin.channels.prices.rules.destroy'), ['scope' => $scope])->assertSessionHasNoErrors();
        $this->assertSame(0, $this->as(1, fn () => ChannelPriceRule::count()));
        $this->assertSame(10, $this->as(1, fn () => ChannelPriceChange::count()));
    }

    public function test_a_rule_for_another_tenants_store_or_an_unknown_channel_is_rejected(): void
    {
        $values = ['markup_percent' => 10, 'markup_amount' => 0, 'rounding_step' => 0, 'rounding_mode' => 'up'];

        $this->actingAs($this->adminA)->put(route('admin.channels.prices.rules.update'), $values + ['scope' => 'account:'.$this->shopB->id])->assertNotFound();
        $this->actingAs($this->adminA)->put(route('admin.channels.prices.rules.update'), $values + ['scope' => 'channel:lazada'])->assertSessionHasErrors('scope');
        $this->actingAs($this->adminA)->put(route('admin.channels.prices.rules.update'), $values + ['scope' => 'account:1 OR 1=1'])->assertSessionHasErrors('scope');

        $this->assertSame(0, app(TenantContext::class)->withoutTenancy(fn () => ChannelPriceRule::count()));
    }

    public function test_another_tenants_products_and_stores_cannot_be_priced(): void
    {
        $this->actingAs($this->adminA)
            ->put(route('admin.channels.prices.base'), ['base' => [$this->productB->id => 1]])
            ->assertSessionHas('success', '0 harga dasar diubah.');
        $this->assertSame('150000.00', $this->as($this->tenantB, fn () => $this->productB->refresh()->base_price));

        $this->actingAs($this->adminA)
            ->put(route('admin.channels.prices.overrides', $this->shopB), ['override' => [$this->productB->id => 1]])
            ->assertNotFound();
        $this->actingAs($this->adminA)
            ->put(route('admin.channels.prices.overrides', $this->shopA), ['override' => [$this->productB->id => 1]])
            ->assertSessionHasNoErrors();
        $this->assertSame(0, app(TenantContext::class)->withoutTenancy(fn () => ChannelPriceOverride::count()));

        $this->actingAs($this->adminA)->put(route('admin.channels.prices.push', $this->shopB), ['price_push_enabled' => 1, 'confirm_price_push' => 1])->assertNotFound();
        $this->actingAs($this->adminA)->get(route('admin.channels.prices.index', ['account' => $this->shopB->id]))->assertSessionHasErrors('account');

        $this->actingAs($this->adminB)->get(route('admin.channels.prices.index'))
            ->assertOk()->assertSee('Toko Beta')->assertDontSee('Toko Alfa')->assertDontSee('Kaos Polos');
    }

    public function test_turning_on_price_push_needs_confirmation_and_the_store_permission(): void
    {
        $this->actingAs($this->pricerA)
            ->put(route('admin.channels.prices.push', $this->shopA), ['price_push_enabled' => 1, 'confirm_price_push' => 1])
            ->assertForbidden();

        $this->actingAs($this->adminA)
            ->put(route('admin.channels.prices.push', $this->shopA), ['price_push_enabled' => 1])
            ->assertSessionHasErrors('confirm_price_push');
        $this->assertFalse($this->as(1, fn () => $this->shopA->refresh()->price_push_enabled));

        $this->actingAs($this->adminA)
            ->put(route('admin.channels.prices.push', $this->shopA), ['price_push_enabled' => 1, 'confirm_price_push' => 1])
            ->assertSessionHasNoErrors();
        $this->assertTrue($this->as(1, fn () => $this->shopA->refresh()->price_push_enabled));
        $this->assertSame('price_push_enabled', $this->as(1, fn () => ChannelPriceChange::sole()->field));

        $this->actingAs($this->adminA)
            ->put(route('admin.channels.prices.push', $this->shopA), ['price_push_enabled' => 0])
            ->assertSessionHasNoErrors();
        $this->assertFalse($this->as(1, fn () => $this->shopA->refresh()->price_push_enabled));
    }

    public function test_price_push_cannot_be_turned_on_for_an_expired_store(): void
    {
        $this->as(1, fn () => $this->shopA->forceFill(['status' => ChannelAccount::STATUS_EXPIRED])->save());

        $this->actingAs($this->adminA)
            ->put(route('admin.channels.prices.push', $this->shopA), ['price_push_enabled' => 1, 'confirm_price_push' => 1])
            ->assertSessionHasErrors('price_push_enabled');
    }

    public function test_the_preview_lists_what_would_be_sent(): void
    {
        $this->actingAs($this->adminA)->get(route('admin.channels.prices.index'))
            ->assertOk()
            ->assertSee('Pratinjau kiriman berikutnya (1 listing)')
            ->assertSee('Kaos Polos Shopee')
            ->assertSee('Akan dikirim');

        $this->as(1, fn () => ChannelListing::query()->update(['price_pushed' => 65000]));

        $this->actingAs($this->adminA)->get(route('admin.channels.prices.index'))
            ->assertOk()->assertSee('Pratinjau kiriman berikutnya (0 listing)')->assertSee('Tidak ada harga yang berubah.');
    }

    public function test_changes_queue_a_push_only_when_sync_and_the_store_switch_are_on(): void
    {
        Queue::fake();

        $this->actingAs($this->adminA)->put(route('admin.channels.prices.base'), ['base' => [$this->kaos->id => 70000]]);
        Queue::assertNotPushed(PushChannelPrices::class);

        $this->as(1, fn () => $this->shopA->forceFill(['price_push_enabled' => true])->save());
        $this->actingAs($this->adminA)->put(route('admin.channels.prices.base'), ['base' => [$this->kaos->id => 71000]]);
        Queue::assertNotPushed(PushChannelPrices::class);

        config(['channels.sync_enabled' => true]);
        $this->actingAs($this->adminA)->put(route('admin.channels.prices.base'), ['base' => [$this->kaos->id => 72000]]);
        Queue::assertPushed(PushChannelPrices::class, fn (PushChannelPrices $job) => $job->accountId === $this->shopA->id && $job->tenantId === 1);
    }
}
