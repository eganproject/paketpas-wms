<?php

namespace Tests\Feature\Platform;

use App\Billing\ModuleAccess;
use App\Billing\Payments;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PlatformAuditLog;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Billing\InteractsWithBilling;
use Tests\TestCase;

/**
 * Dashboard pemilik SaaS: ringkasan, detail klien, profil & kontrak,
 * invoice sekali bayar (implementasi), kontrak minimal saat berhenti,
 * riwayat perubahan, dan hanya admin platform yang bisa membukanya.
 */
class OwnerDashboardTest extends TestCase
{
    use InteractsWithBilling;
    use RefreshDatabase;

    private User $platform;

    private Tenant $client;

    private User $clientAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->travelTo(now()->setDate(2027, 3, 1)->setTime(8, 0));

        $this->platform = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $this->platform->forceFill(['is_platform_admin' => true])->save();

        $this->client = $this->makeTenant('toko-maju');
        $this->clientAdmin = $this->as($this->client, function () {
            $role = Role::create(['name' => 'Pemilik', 'slug' => 'super-admin', 'is_super_admin' => true]);

            return User::factory()->create(['email' => 'owner@toko-maju.test', 'role_id' => $role->id, 'last_login_at' => now()->subDay()]);
        });
    }

    private function next(string $uri, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->platform)->getJson($uri, ['X-Paketpas-Client' => 'next']);
    }

    private function send(string $method, string $uri, array $data = [], ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->platform)->json($method, $uri, $data, ['X-Paketpas-Client' => 'next']);
    }

    /** Langganan aktif Rp 750rb/bln: uji coba lalu invoice pertama dibayar. */
    private function activeSubscription(): Subscription
    {
        $plan = $this->plan(['name' => 'Sewa', 'price_monthly' => 750000, 'price_yearly' => 7500000, 'trial_days' => 0]);
        $this->subscribe($this->client, $plan);
        $this->advance($this->client);
        $invoice = $this->as($this->client, fn () => Invoice::query()->where('status', Invoice::OPEN)->firstOrFail());
        app(Payments::class)->recordManual($invoice, 'TRF-1', $this->platform);

        return $this->sub($this->client);
    }

    public function test_only_platform_admin_can_open_owner_pages(): void
    {
        foreach (['/admin/platform/overview', "/admin/platform/tenants/{$this->client->id}"] as $uri) {
            $this->next($uri, $this->clientAdmin)->assertForbidden();
            $this->next($uri)->assertOk();
        }

        $this->send('PUT', "/admin/platform/tenants/{$this->client->id}/profile", ['contact_name' => 'X'], $this->clientAdmin)->assertForbidden();
        $this->send('POST', "/admin/platform/billing/{$this->client->id}/one-time-invoice", ['description' => 'X', 'amount' => 1], $this->clientAdmin)->assertForbidden();
    }

    public function test_profile_and_contract_are_saved_and_logged(): void
    {
        $this->send('PUT', "/admin/platform/tenants/{$this->client->id}/profile", [
            'contact_name' => 'Bu Sari',
            'contact_phone' => '0812-3456-7890',
            'contact_email' => 'sari@toko-maju.test',
            'business_type' => 'Fashion',
            'city' => 'Bandung',
            'address' => 'Jl. Merdeka 1',
            'notes' => 'Butuh pelatihan gudang',
            'contract_started_on' => '2027-01-15',
            'contract_months' => 12,
        ])->assertOk()->assertJsonPath('flash.success', 'Profil Klien toko-maju disimpan.');

        $tenant = $this->client->fresh();
        $this->assertSame('Bu Sari', $tenant->contact_name);
        $this->assertSame('2028-01-15', $tenant->contractEndsOn()->toDateString());
        $this->assertTrue($tenant->inMinimumContract());

        $log = PlatformAuditLog::query()->where('client_tenant_id', $tenant->id)->where('action', 'tenant.profile')->firstOrFail();
        $this->assertSame([null, 'Bu Sari'], $log->changes['contact_name']);
        $this->assertSame($this->platform->id, $log->user_id);

        $this->send('PUT', "/admin/platform/tenants/{$this->client->id}/profile", ['contact_phone' => 'abc', 'contact_email' => 'bukan-email', 'contract_started_on' => '15/01/2027'])
            ->assertUnprocessable()->assertJsonValidationErrors(['contact_phone', 'contact_email', 'contract_started_on']);

        // Tanpa angka sendiri: kontrak minimal bawaan 6 bulan.
        $this->send('PUT', "/admin/platform/tenants/{$this->client->id}/profile", ['contract_started_on' => '2027-01-15', 'contract_months' => null])->assertOk();
        $this->assertSame('2027-07-15', $this->client->fresh()->contractEndsOn()->toDateString());
    }

    public function test_detail_page_shows_profile_subscription_modules_usage_users_and_history(): void
    {
        $this->activeSubscription();

        $data = $this->next("/admin/platform/tenants/{$this->client->id}")->assertOk()->json('data');

        $this->assertSame('Klien toko-maju', $data['tenant']['name']);
        $this->assertSame('2027-03-01', $data['tenant']['contract_started_on'], 'Kontrak mulai otomatis saat invoice pertama lunas.');
        $this->assertSame('2027-09-01', $data['tenant']['contract_ends_on']);
        $this->assertSame(6, $data['tenant']['contract_months_effective']);
        $this->assertSame('active', $data['subscription']['status']);
        $this->assertArrayHasKey(ModuleAccess::ATTENDANCE, $data['modules']);
        $this->assertSame(['stores', 'users', 'orders_per_month', 'skus'], array_column($data['usage'], 'metric'));
        $this->assertSame('owner@toko-maju.test', $data['users'][0]['email']);
        $this->assertArrayNotHasKey('password', $data['users'][0]);
        $this->assertCount(6, $data['orders']);
        $this->assertNotNull($data['activity']['last_login_at']);
        $this->assertSame(750000, $data['billing']['paid_total']);
        $this->assertNotEmpty($data['events']);
        $this->assertSame([], $data['audit'], 'Belum ada tindakan lewat halaman admin platform.');
    }

    public function test_one_time_setup_invoice_never_moves_the_subscription(): void
    {
        $subscription = $this->activeSubscription();
        $periodEnd = $subscription->current_period_end->toIso8601String();

        $this->send('POST', "/admin/platform/billing/{$this->client->id}/one-time-invoice", [
            'description' => 'Implementasi & Kustomisasi (bulan pertama, remote)',
            'amount' => 7000000,
            'due_in_days' => 14,
        ])->assertOk();

        $invoice = $this->as($this->client, fn () => Invoice::query()->where('kind', Invoice::KIND_ONE_TIME)->with('items')->firstOrFail());
        $this->assertSame(7000000, $invoice->total);
        $this->assertSame(Invoice::OPEN, $invoice->status);
        $this->assertSame('Implementasi & Kustomisasi (bulan pertama, remote)', $invoice->items->first()->description);

        // Klien melihat dua tagihan terbuka bila periode berikutnya juga terbit.
        $this->travelTo($subscription->current_period_end->copy()->subDays(5));
        $this->advance($this->client);
        $open = $this->next('/admin/billing', $this->clientAdmin)->assertOk()->json('data.openInvoices');
        $this->assertCount(2, $open);

        // Membayar invoice implementasi tidak mengubah periode langganan.
        app(Payments::class)->recordManual($invoice, 'TRF-SETUP', $this->platform);
        $after = $this->sub($this->client);
        $this->assertSame(Subscription::ACTIVE, $after->status);
        $this->assertSame($periodEnd, $after->current_period_end->toIso8601String());
        $this->assertSame(Invoice::PAID, $invoice->fresh()->status);

        // Periode berikutnya tetap ditagih seperti biasa (tidak tertukar dengan invoice sekali bayar).
        $this->travelTo($subscription->current_period_end->copy()->addDay());
        $this->advance($this->client);
        $this->assertSame(Subscription::PAST_DUE, $this->sub($this->client)->status);

        // Ganti paket tidak membatalkan atau menerbitkan ulang invoice sekali bayar.
        $this->assertSame(1, $this->as($this->client, fn () => Invoice::query()->where('kind', Invoice::KIND_ONE_TIME)->count()));
        $this->assertTrue(PlatformAuditLog::query()->where('action', 'billing.one_time_invoice')->exists());

        // PDF menyebut "sekali bayar", bukan periode.
        $this->actingAs($this->platform)->get("/admin/platform/billing/invoices/{$invoice->id}/pdf")->assertOk();
    }

    public function test_one_time_invoice_needs_a_subscription_and_valid_amount(): void
    {
        $this->send('POST', "/admin/platform/billing/{$this->client->id}/one-time-invoice", ['description' => 'Implementasi', 'amount' => 7000000])
            ->assertUnprocessable()->assertJsonValidationErrors(['amount']);
        $this->assertSame(0, $this->as($this->client, fn () => Invoice::query()->count()));

        $this->subscribe($this->client);
        $this->send('POST', "/admin/platform/billing/{$this->client->id}/one-time-invoice", ['description' => '', 'amount' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors(['description', 'amount']);
    }

    public function test_cancel_now_keeps_the_setup_invoice_open(): void
    {
        $this->activeSubscription();
        $this->send('POST', "/admin/platform/billing/{$this->client->id}/one-time-invoice", ['description' => 'Implementasi', 'amount' => 7000000])->assertOk();

        $this->send('POST', "/admin/platform/billing/{$this->client->id}/cancel", ['mode' => 'now', 'confirm' => true, 'confirm_early' => true])->assertOk();

        $this->assertSame(Subscription::CANCELLED, $this->sub($this->client)->status);
        $this->assertSame(Invoice::OPEN, $this->as($this->client, fn () => Invoice::query()->where('kind', Invoice::KIND_ONE_TIME)->value('status')));
    }

    public function test_stopping_before_minimum_contract_needs_explicit_confirmation(): void
    {
        $this->activeSubscription();   // kontrak mulai 1 Mar 2027, minimal 6 bulan

        $this->send('POST', "/admin/platform/billing/{$this->client->id}/cancel", ['mode' => 'period_end'])
            ->assertUnprocessable()->assertJsonValidationErrors(['confirm_early']);
        $this->send('POST', "/admin/platform/billing/{$this->client->id}/cancel", ['mode' => 'now', 'confirm' => true])
            ->assertUnprocessable()->assertJsonValidationErrors(['confirm_early']);
        $this->assertFalse($this->sub($this->client)->cancel_at_period_end);

        $this->send('POST', "/admin/platform/billing/{$this->client->id}/cancel", ['mode' => 'period_end', 'confirm_early' => true])->assertOk();
        $this->assertTrue($this->sub($this->client)->cancel_at_period_end);
        $this->assertStringContainsString('sebelum kontrak minimal selesai',
            PlatformAuditLog::query()->where('action', 'billing.cancel.period_end')->value('description'));

        // Setelah kontrak selesai, berhenti tidak perlu konfirmasi tambahan.
        $this->send('POST', "/admin/platform/billing/{$this->client->id}/cancel", ['mode' => 'undo'])->assertOk();
        $this->travelTo(now()->setDate(2027, 9, 2));
        $this->send('POST', "/admin/platform/billing/{$this->client->id}/cancel", ['mode' => 'now', 'confirm' => true])->assertOk();
        $this->assertSame(Subscription::CANCELLED, $this->sub($this->client)->status);
    }

    public function test_module_and_activation_changes_are_logged_with_effect(): void
    {
        $this->send('PUT', "/admin/platform/tenants/{$this->client->id}", [
            'name' => 'Toko Maju Jaya',
            'is_active' => false,
            'modules' => [ModuleAccess::ATTENDANCE => ModuleAccess::OVERRIDE_OFF],
        ])->assertOk();

        $actions = PlatformAuditLog::query()->where('client_tenant_id', $this->client->id)->pluck('description', 'action');
        $this->assertArrayHasKey('tenant.renamed', $actions);
        $this->assertArrayHasKey('tenant.deactivated', $actions);
        $this->assertStringContainsString('sekarang tertutup', $actions['module.'.ModuleAccess::ATTENDANCE]);
        $this->assertFalse(app(ModuleAccess::class)->enabled($this->client->id, ModuleAccess::ATTENDANCE));

        // Simpan ulang tanpa perubahan: tidak ada catatan baru.
        $count = PlatformAuditLog::query()->count();
        $this->send('PUT', "/admin/platform/tenants/{$this->client->id}", [
            'name' => 'Toko Maju Jaya',
            'is_active' => false,
            'modules' => [ModuleAccess::ATTENDANCE => ModuleAccess::OVERRIDE_OFF],
        ])->assertOk();
        $this->assertSame($count, PlatformAuditLog::query()->count());
    }

    public function test_overview_counts_mrr_contracts_trials_overdue_and_quiet_clients(): void
    {
        $this->activeSubscription();   // Rp 750rb/bln, kontrak sampai 1 Sep 2027

        $trial = $this->makeTenant('uji-coba');
        $this->subscribe($trial, $this->plan(['price_monthly' => 500000, 'trial_days' => 5]));

        $yearly = $this->makeTenant('tahunan');
        $plan = $this->plan(['price_monthly' => 1000000, 'price_yearly' => 12000000, 'trial_days' => 0]);
        $this->subscribe($yearly, $plan, Subscription::CYCLE_YEARLY);
        $this->advance($yearly);
        app(Payments::class)->recordManual($this->as($yearly, fn () => Invoice::query()->firstOrFail()), 'TRF-Y', $this->platform);

        $yearly->update(['contract_months' => 12]);   // kontrak sampai Mar 2028: belum perlu diperhatikan
        $this->makeTenant('belum-langganan');

        $this->travelTo(now()->setDate(2027, 7, 25));
        $data = $this->next('/admin/platform/overview')->assertOk()->json('data');

        $this->assertSame(750000 + 1000000, $data['stats']['mrr'], 'Tahunan dihitung per bulan (12 jt / 12).');
        $this->assertSame(1, $data['stats']['without_subscription'], 'Tenant milik admin platform sendiri bukan klien.');
        $this->assertSame(4, $data['stats']['tenants']);
        $this->assertSame(['Klien toko-maju'], array_column($data['contractsEnding'], 'name'));
        $this->assertSame(['Klien uji-coba'], array_column($data['trialsEnding'], 'name'));
        $this->assertSame([], $data['overdue']);
        $this->advance($trial);
        $this->assertSame(['Klien uji-coba'], array_column($this->next('/admin/platform/overview')->json('data.overdue'), 'name'), 'Uji coba habis tanpa bayar = menunggak.');
        $this->assertContains('Klien toko-maju', array_column($data['quiet'], 'name'), 'Login terakhir lebih dari 14 hari lalu.');
        $this->assertSame(6, count($data['revenue']));
        $this->assertSame(750000 + 12000000, array_sum(array_column($data['revenue'], 'amount')));
        $this->assertNotEmpty($data['moduleUsage']);
    }

    public function test_tenant_list_includes_plan_status_and_last_login(): void
    {
        $this->activeSubscription();

        $summary = $this->next('/admin/platform/tenants')->assertOk()->json('data.summary');
        $row = $summary[(string) $this->client->id];
        $this->assertSame('Sewa', $row['plan']);
        $this->assertSame('active', $row['status']);
        $this->assertNotNull($row['last_login_at']);
    }

    public function test_reset_data_keeps_platform_history(): void
    {
        $this->assertContains('platform_audit_logs', \App\Console\Commands\ResetData::KEEP);
    }
}
