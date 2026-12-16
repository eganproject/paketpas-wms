<?php

namespace Tests\Feature\Channels\TiktokShop;

use App\Models\ChannelAccount;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Channels\InteractsWithChannels;
use Tests\TestCase;

/** Menghubungkan toko TikTok Shop: state sekali pakai, per tenant, satu toko satu klien. */
class TiktokShopConnectTest extends TestCase
{
    use InteractsWithChannels;
    use InteractsWithTiktokShop;
    use RefreshDatabase;

    private User $adminA;

    private User $adminB;

    private Tenant $tenantB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTiktokShop();
        $this->seed(RolePermissionSeeder::class);
        $this->adminA = User::where('email', 'admin@paketpas.test')->firstOrFail();

        $this->tenantB = $this->makeTenant('klien-b');
        $this->adminB = $this->as($this->tenantB, function () {
            $role = Role::create(['name' => 'Pemilik B', 'slug' => 'super-admin', 'is_super_admin' => true]);

            return User::factory()->create(['email' => 'admin@klien-b.test', 'role_id' => $role->id]);
        });

        app(TenantContext::class)->setFallback(null);

        $this->tiktok('auth.tiktok-shops.com/api/v2/token/get', [
            'access_token' => 'TT-AT-BARU-rahasia', 'refresh_token' => 'TT-RT-BARU-rahasia',
            'access_token_expire_in' => now()->addDays(7)->getTimestamp(),
            'refresh_token_expire_in' => now()->addDays(60)->getTimestamp(),
            'open_id' => 'OPEN-1', 'seller_name' => 'Penjual',
        ]);
        $this->tiktok('/authorization/shops', ['shops' => [
            ['id' => '7495000002', 'cipher' => 'CIPHER-2', 'code' => 'IDLC2', 'name' => 'Toko Resmi', 'region' => 'ID', 'seller_type' => 'LOCAL'],
            ['id' => '7495000003', 'cipher' => 'CIPHER-3', 'code' => 'IDLC3', 'name' => 'Toko Kedua', 'region' => 'ID', 'seller_type' => 'LOCAL'],
        ]]);
    }

    private function start(User $user): string
    {
        $location = $this->actingAs($user)->get(route('admin.channels.tiktok_shop.connect'))->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith('https://services.tiktokshop.com/open/authorize?', $location);
        $this->assertStringNotContainsString(self::APP_SECRET, $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('7000000000000000001', $query['service_id']);

        return $query['state'];
    }

    public function test_an_admin_connects_every_shop_of_the_authorization_to_their_own_tenant(): void
    {
        $state = $this->start($this->adminB);

        $this->actingAs($this->adminB)
            ->get(route('admin.channels.tiktok_shop.callback', ['state' => $state, 'code' => 'kode-sekali']))
            ->assertRedirect(route('admin.channels.index'))
            ->assertSessionHas('success');

        $rows = DB::table('channel_accounts')->where('channel', 'tiktok_shop')->orderBy('external_shop_id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame([$this->tenantB->id, $this->tenantB->id], $rows->pluck('tenant_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame('Toko Resmi', $rows[0]->name);
        $this->assertSame('ID', $rows[0]->region);
        $this->assertStringNotContainsString('TT-AT-BARU-rahasia', (string) $rows[0]->credentials);

        $account = $this->as($this->tenantB, fn () => ChannelAccount::where('external_shop_id', '7495000002')->firstOrFail());
        $this->assertSame('CIPHER-2', $account->setting('shop_cipher'));
        $this->assertSame('OPEN-1', $account->setting('open_id'));
        $this->assertSame('TT-AT-BARU-rahasia', $account->credential('access_token'));
        $this->assertSame(ChannelAccount::STATUS_CONNECTED, $account->status);

        $exchange = $this->tiktokCalls('auth.tiktok-shops.com/api/v2/token/get')[0];
        $this->assertSame('authorized_code', $this->query($exchange)['grant_type']);
        $this->assertSame('kode-sekali', $this->query($exchange)['auth_code']);
        $this->assertSame(['TT-AT-BARU-rahasia'], $this->tiktokCalls('/authorization/shops')[0]->header('x-tts-access-token'));
    }

    public function test_a_callback_without_the_matching_state_is_refused_before_calling_tiktok(): void
    {
        $this->start($this->adminB);

        $this->actingAs($this->adminB)
            ->get(route('admin.channels.tiktok_shop.callback', ['state' => 'state-palsu', 'code' => 'kode']))
            ->assertRedirect(route('admin.channels.index'))
            ->assertSessionHas('channel_error');

        $this->assertSame([], $this->tiktokCalls());
        $this->assertSame(0, DB::table('channel_accounts')->count());
    }

    public function test_a_state_started_by_another_tenant_cannot_be_used(): void
    {
        $state = $this->start($this->adminA);

        $this->actingAs($this->adminB)
            ->get(route('admin.channels.tiktok_shop.callback', ['state' => $state, 'code' => 'kode']))
            ->assertSessionHas('channel_error');

        $this->assertSame([], $this->tiktokCalls());
    }

    public function test_a_shop_already_owned_by_another_client_is_not_taken_over(): void
    {
        $this->as(1, fn () => $this->tiktokAccount('7495000003'));
        $state = $this->start($this->adminB);

        $this->actingAs($this->adminB)
            ->get(route('admin.channels.tiktok_shop.callback', ['state' => $state, 'code' => 'kode']))
            ->assertSessionHas('success', fn ($m) => str_contains($m, '7495000003'));

        $this->assertSame(1, (int) DB::table('channel_accounts')->where('external_shop_id', '7495000003')->value('tenant_id'));
        $this->assertSame('TT-AT-7495000003-rahasia', TenantContext::current()->run(1, fn () => ChannelAccount::where('external_shop_id', '7495000003')->first()->credential('access_token')));
        $this->assertSame($this->tenantB->id, (int) DB::table('channel_accounts')->where('external_shop_id', '7495000002')->value('tenant_id'));
    }

    public function test_reconnecting_keeps_other_settings_such_as_the_catalog_resume_point(): void
    {
        $this->as($this->tenantB, fn () => $this->tiktokAccount('7495000002', settings: ['listings_resume' => 'tok-5', 'shop_cipher' => 'CIPHER-LAMA']));
        $state = $this->start($this->adminB);

        $this->actingAs($this->adminB)->get(route('admin.channels.tiktok_shop.callback', ['state' => $state, 'code' => 'kode']));

        $account = $this->as($this->tenantB, fn () => ChannelAccount::where('external_shop_id', '7495000002')->firstOrFail());
        $this->assertSame('tok-5', $account->setting('listings_resume'));
        $this->assertSame('CIPHER-2', $account->setting('shop_cipher'));
        $this->assertSame('TT-AT-BARU-rahasia', $account->credential('access_token'));
    }

    public function test_users_without_the_connect_permission_cannot_start(): void
    {
        $user = $this->as(1, fn () => User::factory()->create(['role_id' => Role::create(['name' => 'Gudang', 'slug' => 'gudang-tt'])->id]));

        $this->actingAs($user)->get(route('admin.channels.tiktok_shop.connect'))->assertForbidden();
        $this->assertSame([], $this->tiktokCalls());
    }

    public function test_the_channels_page_offers_both_marketplaces(): void
    {
        $this->actingAs($this->adminA)->get(route('admin.channels.index'))
            ->assertOk()
            ->assertSee(route('admin.channels.shopee.connect'), false)
            ->assertSee(route('admin.channels.tiktok_shop.connect'), false);
    }
}
