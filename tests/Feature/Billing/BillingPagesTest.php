<?php

namespace Tests\Feature\Billing;

use App\Billing\Gateways\FakeGateway;
use App\Billing\Payments;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Plan;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

/**
 * Halaman Langganan klien, halaman tagihan & paket admin platform, PDF,
 * dan isolasi invoice antar klien.
 */
class BillingPagesTest extends TestCase
{
    use InteractsWithBilling;
    use RefreshDatabase;

    private User $adminA;

    private User $staffA;

    private User $platform;

    private Tenant $tenantA;

    private Tenant $tenantB;

    private User $adminB;

    private Invoice $invoiceA;

    private Invoice $invoiceB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->travelTo(now()->setDate(2027, 3, 1)->setTime(8, 0));

        $this->platform = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $this->platform->forceFill(['is_platform_admin' => true])->save();

        $this->tenantA = $this->makeTenant('klien-a');
        $this->tenantB = $this->makeTenant('klien-b');

        [$this->adminA, $this->staffA] = $this->as($this->tenantA, function () {
            $admin = Role::create(['name' => 'Admin', 'slug' => 'admin', 'is_super_admin' => false]);
            $admin->permissions()->sync(Permission::whereIn('slug', ['billing.view', 'billing.pay', 'products.view'])->pluck('id'));
            $staff = Role::create(['name' => 'Staff', 'slug' => 'staff', 'is_super_admin' => false]);
            $staff->permissions()->sync(Permission::whereIn('slug', ['products.view'])->pluck('id'));

            return [
                User::factory()->create(['email' => 'admin@klien-a.test', 'role_id' => $admin->id]),
                User::factory()->create(['email' => 'staff@klien-a.test', 'role_id' => $staff->id]),
            ];
        });
        $this->adminB = $this->as($this->tenantB, function () {
            $role = Role::create(['name' => 'Pemilik', 'slug' => 'super-admin', 'is_super_admin' => true]);

            return User::factory()->create(['email' => 'admin@klien-b.test', 'role_id' => $role->id]);
        });

        $plan = $this->plan(['name' => 'Bisnis', 'max_skus' => 100, 'max_users' => 10]);
        $this->subscribe($this->tenantA, $plan);
        $this->subscribe($this->tenantB, $plan);
        $this->travel(8)->days();
        $this->advance($this->tenantA);
        $this->advance($this->tenantB);
        $this->invoiceA = $this->as($this->tenantA, fn () => Invoice::query()->sole());
        $this->invoiceB = $this->as($this->tenantB, fn () => Invoice::query()->sole());
    }

    public function test_tenant_page_shows_plan_usage_and_own_invoices_only(): void
    {
        $this->actingAs($this->adminA)->get(route('admin.billing.index'))
            ->assertOk()
            ->assertSee('Bisnis')
            ->assertSee('data-usage-row="skus"', false)
            ->assertSee($this->invoiceA->number)
            ->assertDontSee($this->invoiceB->number)
            ->assertSee('Rekening tujuan belum diatur');

        $this->actingAs($this->staffA)->get(route('admin.billing.index'))->assertForbidden();
    }

    public function test_invoice_pdf_is_isolated_between_tenants(): void
    {
        $response = $this->actingAs($this->adminA)->get(route('admin.billing.invoices.pdf', $this->invoiceA));
        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('content-type'));

        $this->actingAs($this->adminA)->get(route('admin.billing.invoices.pdf', $this->invoiceB))->assertNotFound();
        $this->actingAs($this->adminA)->post(route('admin.billing.invoices.pay', $this->invoiceB), ['reference' => 'X'])->assertNotFound();
        $this->assertSame(0, $this->as($this->tenantB, fn () => Payment::query()->count()));

        // Query biasa dari tenant A tidak pernah melihat invoice B.
        $this->assertSame([$this->invoiceA->id], $this->as($this->tenantA, fn () => Invoice::query()->pluck('id')->all()));
    }

    public function test_manual_transfer_flow_tenant_submits_platform_confirms(): void
    {
        config(['billing.manual' => ['bank_name' => 'Bank Contoh', 'account_number' => '000-000', 'account_name' => 'Contoh']]);

        $this->actingAs($this->adminA)->get(route('admin.billing.index'))->assertSee('Bank Contoh')->assertSee('data-pay-form', false);
        $this->actingAs($this->adminA)->post(route('admin.billing.invoices.pay', $this->invoiceA), [])->assertSessionHasErrors('reference');
        $this->actingAs($this->adminA)->post(route('admin.billing.invoices.pay', $this->invoiceA), ['reference' => 'TRF-123'])
            ->assertSessionHas('success');
        // Dua kali kirim ditolak selama yang pertama diperiksa.
        $this->actingAs($this->adminA)->post(route('admin.billing.invoices.pay', $this->invoiceA), ['reference' => 'TRF-124'])
            ->assertSessionHasErrors('invoice');

        $payment = $this->as($this->tenantA, fn () => Payment::query()->sole());
        $this->assertSame(Payment::PENDING, $payment->status);
        $this->assertSame(Invoice::OPEN, $this->invoiceA->fresh()->status);

        // Admin klien tidak bisa mengonfirmasi sendiri.
        $this->actingAs($this->adminB)->post(route('admin.platform.billing.payments.confirm', $payment->id))->assertForbidden();

        $this->actingAs($this->platform)->get(route('admin.platform.billing.index'))
            ->assertOk()->assertSee('TRF-123')->assertSee('Klien klien-a');
        $this->actingAs($this->platform)->post(route('admin.platform.billing.payments.confirm', $payment->id))
            ->assertSessionHas('success');

        $this->assertSame(Payment::CONFIRMED, $payment->fresh()->status);
        $this->assertSame($this->platform->id, $payment->fresh()->reviewed_by);
        $this->assertSame(Invoice::PAID, $this->as($this->tenantA, fn () => $this->invoiceA->fresh()->status));
        $this->assertSame(Subscription::ACTIVE, $this->sub($this->tenantA)->status);
        // Tenant B tidak tersentuh.
        $this->assertSame(Subscription::TRIALING, $this->sub($this->tenantB)->status);
    }

    public function test_platform_can_reject_record_void_and_download_any_invoice(): void
    {
        $payment = app(Payments::class)->submit($this->invoiceB, ['reference' => 'SALAH'], $this->adminB)->payment;

        $this->actingAs($this->platform)->post(route('admin.platform.billing.payments.reject', $payment->id), [])
            ->assertSessionHasErrors('review_note');
        $this->actingAs($this->platform)->post(route('admin.platform.billing.payments.reject', $payment->id), ['review_note' => 'Tidak ada di mutasi'])
            ->assertSessionHas('success');
        $this->assertSame(Payment::REJECTED, $payment->fresh()->status);

        $this->actingAs($this->platform)->get(route('admin.platform.billing.invoices.pdf', $this->invoiceB->id))->assertOk();

        $this->actingAs($this->platform)->post(route('admin.platform.billing.invoices.record', $this->invoiceB->id), ['reference' => 'MUTASI-7'])
            ->assertSessionHas('success');
        $this->assertSame(Invoice::PAID, $this->as($this->tenantB, fn () => $this->invoiceB->fresh()->status));

        $this->actingAs($this->platform)->post(route('admin.platform.billing.invoices.void', $this->invoiceA->id))->assertSessionHas('success');
        $this->assertSame(Invoice::VOID, $this->as($this->tenantA, fn () => $this->invoiceA->fresh()->status));
        // Invoice lunas tidak bisa dibatalkan.
        $this->assertThrows(fn () => $this->manager()->void($this->as($this->tenantB, fn () => $this->invoiceB->fresh())), LogicException::class);
    }

    public function test_platform_subscription_actions(): void
    {
        $tenantC = $this->makeTenant('klien-c');
        $plan = Plan::query()->firstOrFail();

        $this->actingAs($this->platform)->post(route('admin.platform.billing.trial', $tenantC), [
            'plan_id' => $plan->id, 'billing_cycle' => 'yearly',
        ])->assertSessionHas('success');
        $this->assertSame(Subscription::TRIALING, $this->sub($tenantC)->status);
        $this->assertSame('yearly', $this->sub($tenantC)->billing_cycle);

        // Sudah punya langganan: tidak bisa mulai uji coba lagi.
        $this->actingAs($this->platform)->post(route('admin.platform.billing.trial', $tenantC), [
            'plan_id' => $plan->id, 'billing_cycle' => 'monthly',
        ])->assertSessionHas('error');

        $this->actingAs($this->platform)->post(route('admin.platform.billing.cancel', $tenantC), ['mode' => 'period_end']);
        $this->assertTrue($this->sub($tenantC)->cancel_at_period_end);
        $this->actingAs($this->platform)->post(route('admin.platform.billing.cancel', $tenantC), ['mode' => 'now'])
            ->assertSessionHasErrors('confirm');
        $this->actingAs($this->platform)->post(route('admin.platform.billing.cancel', $tenantC), ['mode' => 'now', 'confirm' => 1]);
        $this->assertSame(Subscription::CANCELLED, $this->sub($tenantC)->status);

        $this->actingAs($this->platform)->post(route('admin.platform.billing.reactivate', $tenantC))->assertSessionHas('success');
        $this->assertSame(1, $this->as($tenantC, fn () => Invoice::query()->where('status', Invoice::OPEN)->count()));

        // Admin klien biasa (bahkan Super Admin klien) tidak boleh.
        $this->actingAs($this->adminB)->get(route('admin.platform.billing.index'))->assertForbidden();
        $this->actingAs($this->adminB)->post(route('admin.platform.billing.cancel', $this->tenantA), ['mode' => 'now', 'confirm' => 1])->assertForbidden();
    }

    public function test_plans_are_managed_by_platform_admin_only_and_seeded_as_inactive_placeholders(): void
    {
        $this->seed(PlanSeeder::class);
        $seeded = Plan::query()->where('code', 'dasar')->firstOrFail();
        $this->assertFalse($seeded->is_active);
        $this->assertSame(0, $seeded->price_monthly);

        $this->actingAs($this->adminB)->get(route('admin.platform.plans.index'))->assertForbidden();
        $this->actingAs($this->adminB)->post(route('admin.platform.plans.store'), ['name' => 'X', 'price_monthly' => 1, 'price_yearly' => 1])->assertForbidden();

        $this->actingAs($this->platform)->get(route('admin.platform.plans.index'))->assertOk()->assertSee('Dasar (contoh)');
        $this->actingAs($this->platform)->put(route('admin.platform.plans.update', $seeded), [
            'name' => 'Dasar', 'price_monthly' => 199000, 'price_yearly' => 1990000, 'max_skus' => '', 'is_active' => 1,
        ])->assertSessionHas('success');
        $seeded->refresh();
        $this->assertSame(199000, $seeded->price_monthly);
        $this->assertNull($seeded->max_skus);
        $this->assertTrue($seeded->is_active);

        // Seeder dijalankan ulang tidak menimpa harga yang sudah diisi.
        $this->seed(PlanSeeder::class);
        $this->assertSame(199000, $seeded->fresh()->price_monthly);
    }

    public function test_tenant_admin_sees_nothing_of_other_tenants_in_billing_page_and_platform_page_lists_all(): void
    {
        $this->actingAs($this->adminB)->get(route('admin.billing.index'))
            ->assertOk()->assertSee($this->invoiceB->number)->assertDontSee($this->invoiceA->number);

        $this->actingAs($this->platform)->get(route('admin.platform.billing.index'))
            ->assertOk()->assertSee($this->invoiceA->number)->assertSee($this->invoiceB->number);
    }

    public function test_gateway_webhook_extension_point(): void
    {
        // Transfer manual tidak punya webhook.
        $this->postJson('/api/webhooks/billing/manual', [])->assertNotFound();
        $this->postJson('/api/webhooks/billing/tidak_ada', [])->assertNotFound();

        config(['billing.gateway' => 'fake']);
        $attempt = app(Payments::class)->submit($this->invoiceA, [], $this->adminA);
        $this->assertNotNull($attempt->redirectUrl);

        $this->postJson('/api/webhooks/billing/fake', ['id' => $attempt->payment->external_id, 'status' => 'paid'])->assertUnauthorized();
        $this->postJson('/api/webhooks/billing/fake', ['id' => $attempt->payment->external_id, 'status' => 'paid'], ['X-Fake-Signature' => 'fake-secret'])
            ->assertOk()->assertJsonPath('known', true);

        $this->assertSame(Subscription::ACTIVE, $this->sub($this->tenantA)->status);
    }

    public function test_fake_gateway_refuses_to_run_outside_tests(): void
    {
        $this->app['env'] = 'production';

        try {
            $this->expectException(LogicException::class);
            new FakeGateway;
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function test_billing_migration_rolls_back_cleanly(): void
    {
        $billing = 'database/migrations/2026_12_15_000007_create_billing_tables.php';
        Artisan::call('migrate:rollback', ['--path' => $billing, '--force' => true]);
        $this->assertFalse(Schema::hasTable('invoices'));
        $this->assertFalse(Schema::hasTable('plans'));
        Artisan::call('migrate', ['--path' => $billing, '--force' => true]);
        $this->assertTrue(Schema::hasTable('invoices'));
    }

    public function test_fake_gateway_webhook_does_not_exist_outside_tests(): void
    {
        $this->app['env'] = 'production';

        try {
            $this->postJson('/api/webhooks/billing/fake', ['id' => 'x', 'status' => 'paid'])->assertNotFound();
        } finally {
            $this->app['env'] = 'testing';
        }
    }
}
