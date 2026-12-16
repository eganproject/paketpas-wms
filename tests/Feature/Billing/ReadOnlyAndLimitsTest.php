<?php

namespace Tests\Feature\Billing;

use App\Billing\BillingState;
use App\Billing\Payments;
use App\Billing\PlanLimitReached;
use App\Billing\UsageMeter;
use App\Channels\Drivers\FakeChannelDriver;
use App\Models\ChannelAccount;
use App\Models\ChannelWebhookEvent;
use App\Models\Invoice;
use App\Models\MobileToken;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Channels\InteractsWithChannels;
use Tests\TestCase;

/**
 * Ditangguhkan/berhenti = hanya baca, data tetap ada. Batas keras paket
 * menolak penambahan baru; pesanan hanya diberi peringatan.
 */
class ReadOnlyAndLimitsTest extends TestCase
{
    use InteractsWithBilling, InteractsWithChannels {
        InteractsWithBilling::makeTenant insteadof InteractsWithChannels;
        InteractsWithBilling::as insteadof InteractsWithChannels;
    }
    use RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeChannel();
        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::findOrFail(1);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
    }

    private function suspend(): void
    {
        $this->subscribe($this->tenant);
        $this->travel(15)->days();
        $this->advance($this->tenant);
        $this->travel(8)->days();
        $this->advance($this->tenant);
        $this->assertSame(Subscription::SUSPENDED, $this->sub($this->tenant)->status);
    }

    public function test_suspended_tenant_can_read_but_not_write_and_keeps_its_data(): void
    {
        $product = $this->product('KAOS-1', 7, ['name' => 'Kaos Polos']);
        $productCount = Product::count();
        $this->suspend();

        // Data tetap ada dan bisa dibuka.
        $this->assertSame($productCount, Product::count());
        $this->actingAs($this->admin)->get(route('admin.products.index'))->assertOk()->assertSee('Kaos Polos')
            ->assertSee('data-billing-read-only', false);

        // Menulis ditolak dengan pesan, data tidak berubah.
        $this->actingAs($this->admin)->from(route('admin.products.index'))
            ->put(route('admin.products.update', $product), ['sku' => 'KAOS-1', 'name' => 'Diubah', 'unit' => 'pcs', 'min_stock' => 0])
            ->assertRedirect(route('admin.products.index'))
            ->assertSessionHas('error');
        $this->assertSame('Kaos Polos', $product->fresh()->name);

        // JSON / aplikasi HP: 423.
        $token = MobileToken::issue($this->admin, 'Tes')[1];
        $this->withToken($token)->postJson('/api/mobile/retur/resi', ['code' => 'R-1'])
            ->assertStatus(423)->assertJsonPath('read_only', true);
        $this->withToken($token)->getJson('/api/mobile/me')->assertOk();

        // Halaman Langganan tetap bisa dipakai untuk membayar.
        $invoice = $this->as($this->tenant, fn () => Invoice::query()->sole());
        $this->actingAs($this->admin)->post(route('admin.billing.invoices.pay', $invoice), ['reference' => 'TRF-9'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    public function test_cancelled_tenant_is_read_only_too_and_payment_restores_writes(): void
    {
        $product = $this->product('KAOS-1', 0, ['name' => 'Kaos Polos']);
        $this->subscribe($this->tenant);
        $this->manager()->cancelNow($this->sub($this->tenant));

        $this->actingAs($this->admin)->put(route('admin.products.update', $product), ['name' => 'X'])->assertSessionHas('error');

        $invoice = $this->manager()->reactivate($this->sub($this->tenant));
        app(Payments::class)->recordManual($invoice, 'TRF-2', $this->admin);

        $this->assertFalse($this->sub($this->tenant)->isReadOnly());
        $this->actingAs($this->admin)->get(route('admin.products.index'))->assertOk()->assertDontSee('data-billing-read-only', false);
    }

    public function test_past_due_tenant_can_still_write_and_sees_a_warning(): void
    {
        $this->subscribe($this->tenant);
        $this->travel(15)->days();
        $this->advance($this->tenant);
        $this->assertSame(Subscription::PAST_DUE, $this->sub($this->tenant)->status);

        $this->actingAs($this->admin)->get(route('admin.products.index'))->assertOk()->assertSee('lewat jatuh tempo');
        $this->assertFalse(app(BillingState::class)->isReadOnly(1));
    }

    public function test_suspended_tenant_is_skipped_by_channel_sync_and_webhooks(): void
    {
        $this->account('SHOP-1', ['order_sync_enabled' => true]);
        $this->suspend();
        Queue::fake();

        Artisan::call('channels:dispatch');
        Queue::assertNothingPushed();
        $this->assertStringNotContainsString('tenant 1,', Artisan::output());

        $body = json_encode(['shop_id' => 'SHOP-1', 'type' => 'order_status', 'order_id' => 'O-1']);
        $this->call('POST', '/api/webhooks/channels/fake', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_FAKE_SIGNATURE' => FakeChannelDriver::sign($body),
        ], $body)->assertSuccessful();
        $this->assertSame(0, ChannelWebhookEvent::query()->count());
    }

    public function test_hard_limits_block_new_skus_users_and_stores_but_not_existing_data(): void
    {
        $this->product('A-1');
        $this->product('A-2');
        $this->subscribe($this->tenant, $this->plan(['max_skus' => 2, 'max_users' => 1, 'max_stores' => 0]));

        try {
            $this->product('A-3');
            $this->fail('SKU ketiga seharusnya ditolak.');
        } catch (PlanLimitReached $e) {
            $this->assertStringContainsString('SKU maksimal 2', $e->getMessage());
        }

        // Menonaktifkan satu membuka tempat; mengaktifkannya lagi ditolak saat penuh.
        $a1 = Product::where('sku', 'A-1')->firstOrFail();
        $a1->update(['is_active' => false]);
        $this->product('A-3');
        $this->expectException(PlanLimitReached::class);
        $a1->update(['is_active' => true]);
    }

    public function test_user_and_store_limits_and_web_form_message(): void
    {
        $this->subscribe($this->tenant, $this->plan(['max_users' => 1, 'max_stores' => 0]));

        $this->assertThrows(fn () => User::factory()->create(), PlanLimitReached::class);
        $this->assertThrows(fn () => $this->account('SHOP-9'), PlanLimitReached::class);

        // Lewat form: kembali dengan pesan, bukan galat 500.
        $this->actingAs($this->admin)->from(route('admin.users.create'))
            ->post(route('admin.users.store'), [
                'name' => 'Baru', 'email' => 'baru@paketpas.test', 'password' => 'rahasia123',
                'password_confirmation' => 'rahasia123', 'role_id' => $this->admin->role_id, 'is_active' => 1,
            ])
            ->assertRedirect(route('admin.users.create'))
            ->assertSessionHasErrors('plan_limit');
    }

    public function test_orders_limit_only_warns_and_levels(): void
    {
        $this->subscribe($this->tenant, $this->plan(['max_orders_per_month' => 10, 'max_skus' => 5]));
        $meter = app(UsageMeter::class);

        $this->assertSame(UsageMeter::OK, $meter->level(7, 10));
        $this->assertSame(UsageMeter::WARN, $meter->level(8, 10));
        $this->assertSame(UsageMeter::FULL, $meter->level(10, 10));
        $this->assertSame(UsageMeter::OVER, $meter->level(11, 10));
        $this->assertSame(UsageMeter::OK, $meter->level(1000, null));
        $this->assertFalse($meter->isHard('orders_per_month'));

        foreach (range(1, 4) as $i) {
            $this->product('S-'.$i);
        }
        $warnings = collect($meter->warnings(1))->keyBy('metric');
        $this->assertSame(UsageMeter::WARN, $warnings['skus']['level']);

        $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk()->assertSee('Mendekati batas paket');
    }

    public function test_tenant_without_subscription_is_never_limited(): void
    {
        foreach (range(1, 30) as $i) {
            $this->product('FREE-'.$i);
        }

        $this->assertSame([], app(UsageMeter::class)->warnings(1));
        $this->assertFalse(app(BillingState::class)->isReadOnly(1));
    }

    public function test_suspended_tenant_cannot_connect_new_marketplace_shops(): void
    {
        $this->suspend();

        foreach (['shopee', 'tiktok_shop'] as $channel) {
            $this->actingAs($this->admin)->get(route("admin.channels.{$channel}.connect"))
                ->assertRedirect(route('admin.channels.index'))->assertSessionHas('channel_error');
            $this->actingAs($this->admin)->get(route("admin.channels.{$channel}.callback", ['code' => 'x', 'state' => 'y']))
                ->assertRedirect(route('admin.channels.index'))->assertSessionHas('channel_error');
        }
        $this->assertSame(0, ChannelAccount::query()->withoutGlobalScopes()->count());
    }
}
