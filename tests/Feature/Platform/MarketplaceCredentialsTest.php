<?php

namespace Tests\Feature\Platform;

use App\Channels\SecretRedactor;
use App\Channels\Shopee\ShopeeClient;
use App\Channels\Shopee\ShopeeDriver;
use App\Channels\TiktokShop\TiktokShopClient;
use App\Channels\TiktokShop\TiktokShopDriver;
use App\Console\Commands\ResetData;
use App\Http\Controllers\Admin\Channels\RedirectsConnectErrors;
use App\Models\PlatformSetting;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Platform\MarketplaceCredentials;
use App\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Channels\InteractsWithChannels;
use Tests\TestCase;

/**
 * Kunci app partner Shopee & TikTok Shop dari halaman Admin Platform ›
 * Kunci Marketplace: hanya admin platform, terenkripsi, tidak bocor ke
 * HTML/log, mengalahkan .env, dan .env tetap jadi cadangan.
 */
class MarketplaceCredentialsTest extends TestCase
{
    use InteractsWithChannels;
    use RefreshDatabase;

    private const PARTNER_KEY = 'partner-key-dari-halaman-rahasia-123';

    private const PUSH_KEY = 'push-key-dari-halaman-rahasia-456';

    private const APP_SECRET = 'app-secret-dari-halaman-rahasia-789';

    private User $platform;

    private User $superAdmin;

    private User $staff;

    private User $adminB;

    private Tenant $tenantB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        // Tanpa .env: semua kunci kosong.
        config([
            'shopee.environment' => 'live',
            'shopee.partner_id' => null, 'shopee.partner_key' => null, 'shopee.push_key' => null,
            'shopee.redirect_url' => null, 'shopee.webhook_url' => null,
            'tiktok_shop.app_key' => null, 'tiktok_shop.app_secret' => null, 'tiktok_shop.service_id' => null,
        ]);
        Http::preventStrayRequests();
        Http::fake();

        $this->superAdmin = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $this->platform = User::factory()->create(['role_id' => $this->superAdmin->role_id, 'email' => 'platform@paketpas.test']);
        $this->platform->forceFill(['is_platform_admin' => true])->save();
        $this->staff = User::factory()->create(['role_id' => Role::where('slug', 'staff-gudang')->value('id')]);

        $this->tenantB = $this->makeTenant('klien-b');
        $this->adminB = $this->as($this->tenantB, function () {
            $role = Role::create(['name' => 'Pemilik B', 'slug' => 'super-admin', 'is_super_admin' => true]);

            return User::factory()->create(['email' => 'admin@klien-b.test', 'role_id' => $role->id]);
        });
        app(TenantContext::class)->setFallback(null);
    }

    private function credentials(): MarketplaceCredentials
    {
        $credentials = app(MarketplaceCredentials::class);
        $credentials->flush();

        return $credentials;
    }

    private function saveShopee(User $user, array $input = [])
    {
        return $this->actingAs($user)->put(route('admin.platform.marketplace-credentials.update', 'shopee'), $input + [
            'shopee_environment' => 'sandbox',
            'shopee_partner_id' => '2001234',
            'shopee_partner_key' => self::PARTNER_KEY,
            'shopee_push_key' => self::PUSH_KEY,
        ]);
    }

    private function saveTiktok(User $user, array $input = [])
    {
        return $this->actingAs($user)->put(route('admin.platform.marketplace-credentials.update', 'tiktok_shop'), $input + [
            'tiktok_shop_app_key' => 'app-key-halaman',
            'tiktok_shop_app_secret' => self::APP_SECRET,
            'tiktok_shop_service_id' => '7000000000000000999',
        ]);
    }

    public function test_only_the_platform_admin_can_open_and_save_the_page(): void
    {
        $this->actingAs($this->platform)->get(route('admin.platform.marketplace-credentials.index'))
            ->assertOk()
            ->assertSee(url('/admin/channels/shopee/callback'))
            ->assertSee(url('/api/webhooks/channels/shopee'))
            ->assertSee(url('/admin/channels/tiktok-shop/callback'))
            ->assertSee(url('/api/webhooks/channels/tiktok_shop'));

        // Super Admin klien (termasuk klien 1) dan staf tidak boleh.
        foreach ([$this->superAdmin, $this->staff, $this->adminB] as $user) {
            $this->actingAs($user)->get(route('admin.platform.marketplace-credentials.index'))->assertForbidden();
            $this->saveShopee($user)->assertForbidden();
            $this->saveTiktok($user)->assertForbidden();
        }

        $this->assertSame(0, DB::table('platform_settings')->count());
        $this->assertSame(0, DB::table('platform_setting_changes')->count());

        $this->actingAs($this->platform)->get(route('admin.platform.tenants.index'));
        $this->actingAs($this->superAdmin)->get(route('admin.channels.index'))->assertDontSee(route('admin.platform.marketplace-credentials.index'));
    }

    public function test_saved_secrets_are_encrypted_and_never_shown_or_logged(): void
    {
        Log::spy();

        $this->saveShopee($this->platform)->assertRedirect(route('admin.platform.marketplace-credentials.index'))->assertSessionHas('success');
        $this->saveTiktok($this->platform)->assertSessionHas('success');

        foreach ([self::PARTNER_KEY, self::PUSH_KEY, self::APP_SECRET] as $secret) {
            $this->assertDatabaseMissing('platform_settings', ['value' => $secret]);
            $raw = (string) DB::table('platform_settings')->whereRaw('1=1')->pluck('value')->implode('|');
            $this->assertStringNotContainsString($secret, $raw);
        }

        $raw = DB::table('platform_settings')->where('key', 'shopee.partner_key')->value('value');
        $this->assertSame(self::PARTNER_KEY, decrypt($raw, false));
        $this->assertSame($this->platform->id, PlatformSetting::find('shopee.partner_key')->updated_by);
        $this->assertSame(7, DB::table('platform_setting_changes')->where('user_id', $this->platform->id)->where('action', 'set')->count());

        $html = $this->actingAs($this->platform)->get(route('admin.platform.marketplace-credentials.index'))
            ->assertOk()
            ->assertSee('2001234')          // bukan rahasia: boleh tampil
            ->assertSee('app-key-halaman')
            ->getContent();

        foreach ([self::PARTNER_KEY, self::PUSH_KEY, self::APP_SECRET] as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }

        $this->assertStringNotContainsString(self::PARTNER_KEY, json_encode(PlatformSetting::all()->toArray()));

        Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context = []) {
            $dump = $message.json_encode($context);

            return ! str_contains($dump, self::PARTNER_KEY) && ! str_contains($dump, self::APP_SECRET) && ! str_contains($dump, self::PUSH_KEY);
        });
        Log::shouldNotHaveReceived('info', fn (string $message, array $context = []) => str_contains($message.json_encode($context), self::PARTNER_KEY));
    }

    public function test_database_values_beat_env_and_env_is_the_fallback(): void
    {
        config([
            'shopee.partner_id' => '1000001', 'shopee.partner_key' => 'kunci-env', 'shopee.environment' => 'live',
            'tiktok_shop.app_key' => 'app-key-env', 'tiktok_shop.app_secret' => 'secret-env',
        ]);

        $client = app(ShopeeClient::class);
        $this->assertTrue($client->isConfigured());
        $this->assertSame(1000001, $client->partnerId());
        $this->assertSame(MarketplaceCredentials::SOURCE_ENV, $this->credentials()->source('shopee.partner_key'));

        $this->saveShopee($this->platform);
        $this->saveTiktok($this->platform);
        $this->credentials();

        $this->assertSame(2001234, $client->partnerId());
        $this->assertSame('sandbox', $client->environment());
        $this->assertSame(hash_hmac('sha256', '2001234/api/v2/x1700000000', self::PARTNER_KEY), $client->sign('/api/v2/x', 1700000000));
        $this->assertStringStartsWith('https://openplatform.sandbox.test-stable.shopee.sg/api/v2/shop/auth_partner?', $client->authorizationUrl('https://paketpas.test/cb'));

        $tiktok = app(TiktokShopClient::class);
        $this->assertSame('app-key-halaman', $tiktok->appKey());
        $this->assertSame(hash_hmac('sha256', 'app-key-halaman{}', self::APP_SECRET), $tiktok->webhookSignature('{}'));
        $this->assertStringContainsString('service_id=7000000000000000999', $tiktok->authorizationUrl('s'));

        // Rahasia dibiarkan kosong saat simpan ulang = tidak diubah.
        $this->saveShopee($this->platform, ['shopee_partner_key' => '', 'shopee_push_key' => ''])->assertSessionHas('success');
        $this->assertSame(self::PARTNER_KEY, $this->credentials()->string('shopee.partner_key'));

        // Dikosongkan lewat centang: .env dipakai lagi.
        $this->saveShopee($this->platform, [
            'shopee_environment' => '', 'shopee_partner_id' => '', 'shopee_partner_key' => '',
            'clear' => ['shopee_partner_key' => '1', 'shopee_push_key' => '1'],
        ])->assertSessionHas('success');
        $this->credentials();

        $this->assertSame(0, DB::table('platform_settings')->where('key', 'like', 'shopee.%')->count());
        $this->assertSame(1000001, $client->partnerId());
        $this->assertSame('live', $client->environment());
        $this->assertSame(MarketplaceCredentials::SOURCE_ENV, $this->credentials()->source('shopee.partner_key'));
        $this->assertSame(4, DB::table('platform_setting_changes')->where('action', 'cleared')->count());
    }

    public function test_webhook_signatures_are_checked_with_the_saved_keys(): void
    {
        config(['shopee.webhook_url' => 'https://paketpas.test/api/webhooks/channels/shopee', 'shopee.partner_key' => 'kunci-env', 'shopee.partner_id' => '1']);
        $body = '{"code":3,"shop_id":1,"data":{"ordersn":"A"}}';
        $url = 'https://paketpas.test/api/webhooks/channels/shopee';

        $this->saveShopee($this->platform);
        $this->saveTiktok($this->platform);
        $this->credentials();

        $shopee = app(ShopeeDriver::class);
        $this->assertTrue($shopee->verifyWebhook($body, ['authorization' => hash_hmac('sha256', $url.'|'.$body, self::PUSH_KEY)]));
        $this->assertTrue($shopee->verifyWebhook($body, ['authorization' => hash_hmac('sha256', $url.'|'.$body, self::PARTNER_KEY)]));
        // Kunci .env yang sudah digantikan tidak lagi berlaku.
        $this->assertFalse($shopee->verifyWebhook($body, ['authorization' => hash_hmac('sha256', $url.'|'.$body, 'kunci-env')]));

        $tiktok = app(TiktokShopDriver::class);
        $this->assertTrue($tiktok->verifyWebhook($body, ['authorization' => hash_hmac('sha256', 'app-key-halaman'.$body, self::APP_SECRET)]));
        $this->assertFalse($tiktok->verifyWebhook($body, ['authorization' => hash_hmac('sha256', 'app-key-halaman'.$body, 'salah')]));
    }

    public function test_secrets_are_redacted_from_error_messages(): void
    {
        $this->saveShopee($this->platform);
        $this->credentials();

        $this->assertStringNotContainsString(self::PARTNER_KEY, SecretRedactor::message('galat memantulkan '.self::PARTNER_KEY.' di pesan'));
    }

    public function test_connect_without_keys_stays_on_the_store_page_and_explains_why(): void
    {
        // Admin klien: diberi tahu menghubungi admin Paketpas, tetap di Toko Marketplace.
        foreach (['shopee' => 'Shopee', 'tiktok_shop' => 'TikTok Shop'] as $channel => $title) {
            $this->actingAs($this->superAdmin)->get(route("admin.channels.{$channel}.connect"))
                ->assertRedirect(route('admin.channels.index'))
                ->assertSessionHas('channel_error', RedirectsConnectErrors::credentialsMissingMessage($title));
        }

        $this->actingAs($this->superAdmin)->get(route('admin.channels.index'))
            ->assertOk();

        $this->actingAs($this->superAdmin)->withSession(['channel_error' => 'Pesan uji galat'])
            ->get(route('admin.channels.index'))
            ->assertViewHas('connectError', 'Pesan uji galat');

        // Kembali dari situs marketplace ke alamat lama: halaman pengalih
        // menyimpan pesannya sampai halaman Next.js mengambil data.
        $this->actingAs($this->superAdmin)->get(route('admin.channels.shopee.connect'));
        $this->withHeaders([])->get(route('admin.channels.index'))->assertOk();
        $this->withHeader('X-Paketpas-Client', 'next')->get(route('admin.channels.index'))
            ->assertJsonPath('data.connectError', RedirectsConnectErrors::credentialsMissingMessage('Shopee'));
        $this->withHeader('X-Paketpas-Client', 'next')->get(route('admin.channels.index'))
            ->assertJsonPath('data.connectError', null);
        $this->flushHeaders();

        // Admin platform: diarahkan ke halaman kunci.
        $this->actingAs($this->platform)->get(route('admin.channels.shopee.connect'))
            ->assertRedirect(route('admin.platform.marketplace-credentials.index'))
            ->assertSessionHas('error');
        $this->actingAs($this->platform)->get(route('admin.channels.index'))
            ->assertViewHas('missingCredentials', fn (array $missing) => in_array('Partner ID', $missing['shopee'], true)
                && in_array('Partner Key', $missing['shopee'], true));

        // Setelah kunci diisi, tombol langsung menuju Shopee (klien lain juga).
        $this->saveShopee($this->platform);
        $this->credentials();

        $location = $this->actingAs($this->adminB)->get(route('admin.channels.shopee.connect'))->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://openplatform.sandbox.test-stable.shopee.sg/api/v2/shop/auth_partner?partner_id=2001234', $location);
        $this->assertStringNotContainsString(self::PARTNER_KEY, $location);
        $this->actingAs($this->adminB)->get(route('admin.channels.index'))->assertDontSee('Hubungkan toko Shopee belum bisa dipakai.');
    }

    public function test_callback_errors_return_to_the_store_page(): void
    {
        $this->actingAs($this->superAdmin)
            ->get(route('admin.channels.shopee.callback', ['state' => 'tebakan', 'code' => 'x', 'shop_id' => '1']))
            ->assertRedirect(route('admin.channels.index'))
            ->assertSessionHas('channel_error');

        $this->actingAs($this->superAdmin)
            ->get(route('admin.channels.tiktok_shop.callback', ['state' => 'tebakan', 'code' => 'x']))
            ->assertRedirect(route('admin.channels.index'))
            ->assertSessionHas('channel_error');
    }

    public function test_settings_are_global_and_survive_a_tenant_data_reset(): void
    {
        $this->saveShopee($this->platform);

        $this->artisan('reset:data', ['--tenant' => 1, '--force' => true])->assertSuccessful();
        $this->assertSame(4, DB::table('platform_settings')->count());
        // Tanpa --tenant (satu klien saja) tabel ini juga dipertahankan.
        $this->assertContains('platform_settings', ResetData::KEEP);
        $this->assertContains('platform_setting_changes', ResetData::KEEP);
        $this->assertFalse(Schema::hasColumn('platform_settings', 'tenant_id'));
    }
}
