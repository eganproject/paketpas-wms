<?php

namespace Tests\Feature\Channels\Shopee;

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

/** Menghubungkan toko Shopee: state sekali pakai, per tenant, satu toko satu klien. */
class ShopeeConnectTest extends TestCase
{
    use InteractsWithChannels;
    use InteractsWithShopee;
    use RefreshDatabase;

    private User $adminA;

    private User $adminB;

    private Tenant $tenantB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpShopee();
        $this->seed(RolePermissionSeeder::class);
        $this->adminA = User::where('email', 'admin@paketpas.test')->firstOrFail();

        $this->tenantB = $this->makeTenant('klien-b');
        $this->adminB = $this->as($this->tenantB, function () {
            $role = Role::create(['name' => 'Pemilik B', 'slug' => 'super-admin', 'is_super_admin' => true]);

            return User::factory()->create(['email' => 'admin@klien-b.test', 'role_id' => $role->id]);
        });

        app(TenantContext::class)->setFallback(null);

        $this->shopee('/api/v2/auth/token/get', ['access_token' => 'AT-BARU-rahasia', 'refresh_token' => 'RT-BARU-rahasia', 'expire_in' => 14400]);
        $this->shopee('/api/v2/shop/get_shop_info', ['shop_name' => 'Toko Resmi', 'region' => 'ID']);
    }

    /** Mulai hubungkan, lalu kembalikan state dari URL otorisasi. */
    private function start(User $user): string
    {
        $location = $this->actingAs($user)->get(route('admin.channels.shopee.connect'))->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith('https://partner.shopeemobile.com/api/v2/shop/auth_partner?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        parse_str((string) parse_url($query['redirect'], PHP_URL_QUERY), $redirect);
        $this->assertStringNotContainsString(self::PARTNER_KEY, $location);

        return $redirect['state'];
    }

    public function test_an_admin_connects_a_shop_to_their_own_tenant(): void
    {
        $state = $this->start($this->adminB);

        $this->actingAs($this->adminB)
            ->get(route('admin.channels.shopee.callback', ['state' => $state, 'code' => 'kode-sekali', 'shop_id' => '700002']))
            ->assertRedirect(route('admin.channels.index'))
            ->assertSessionHas('success');

        $row = DB::table('channel_accounts')->where('external_shop_id', '700002')->first();
        $this->assertSame($this->tenantB->id, (int) $row->tenant_id);
        $this->assertSame('Toko Resmi', $row->name);
        $this->assertSame('ID', $row->region);
        $this->assertSame('shopee', $row->channel);
        $this->assertStringNotContainsString('AT-BARU-rahasia', (string) $row->credentials);

        $exchange = $this->shopeeCalls('/api/v2/auth/token/get')[0];
        $this->assertSame(['code' => 'kode-sekali', 'partner_id' => self::PARTNER_ID, 'shop_id' => 700002], $exchange->data());
    }

    public function test_a_callback_without_the_matching_state_is_refused_before_calling_shopee(): void
    {
        $this->start($this->adminA);

        $this->actingAs($this->adminA)
            ->get(route('admin.channels.shopee.callback', ['state' => 'tebakan', 'code' => 'kode', 'shop_id' => '700001']))
            ->assertRedirect(route('admin.channels.index'))
            ->assertSessionHas('channel_error');

        $this->assertSame([], $this->shopeeCalls('/api/v2/auth/token/get'));
        $this->assertSame(0, DB::table('channel_accounts')->count());
    }

    public function test_a_state_is_single_use_and_expires(): void
    {
        $state = $this->start($this->adminA);
        $params = ['state' => $state, 'code' => 'kode', 'shop_id' => '700001'];

        $this->actingAs($this->adminA)->get(route('admin.channels.shopee.callback', $params))->assertSessionHas('success');
        $this->actingAs($this->adminA)->get(route('admin.channels.shopee.callback', $params))->assertSessionHas('channel_error');

        $state = $this->start($this->adminA);
        $this->travel(16)->minutes();
        $this->actingAs($this->adminA)->get(route('admin.channels.shopee.callback', ['state' => $state] + $params))->assertSessionHas('channel_error');

        $this->assertCount(1, $this->shopeeCalls('/api/v2/auth/token/get'));
    }

    public function test_a_shop_already_owned_by_another_client_is_not_taken_over(): void
    {
        $this->as($this->tenantB, fn () => $this->shopeeAccount('700002'));
        $state = $this->start($this->adminA);

        $this->actingAs($this->adminA)
            ->get(route('admin.channels.shopee.callback', ['state' => $state, 'code' => 'kode', 'shop_id' => '700002']))
            ->assertSessionHas('channel_error');

        $this->assertSame(1, DB::table('channel_accounts')->where('external_shop_id', '700002')->count());
        $this->assertSame($this->tenantB->id, (int) DB::table('channel_accounts')->where('external_shop_id', '700002')->value('tenant_id'));
        $this->assertSame('AT-700002-rahasia', $this->as($this->tenantB, fn () => ChannelAccount::first()->credential('access_token')));
    }

    public function test_a_main_account_authorization_connects_every_returned_shop(): void
    {
        $this->shopeeRoutes['/api/v2/auth/token/get'] = [['access_token' => 'AT', 'refresh_token' => 'RT', 'expire_in' => 14400, 'shop_id_list' => [700005, 700006]]];
        $state = $this->start($this->adminA);

        $this->actingAs($this->adminA)
            ->get(route('admin.channels.shopee.callback', ['state' => $state, 'code' => 'kode', 'main_account_id' => '55']))
            ->assertSessionHas('success');

        $this->assertSame(['700005', '700006'], DB::table('channel_accounts')->orderBy('external_shop_id')->pluck('external_shop_id')->all());
    }

    public function test_users_without_the_connect_permission_cannot_start(): void
    {
        $staff = $this->as(1, function () {
            $role = Role::create(['name' => 'Staf', 'slug' => 'staf-gudang']);

            return User::factory()->create(['email' => 'staf@paketpas.test', 'role_id' => $role->id]);
        });

        $this->actingAs($staff)->get(route('admin.channels.shopee.connect'))->assertForbidden();
        $this->actingAs($staff)->get(route('admin.channels.shopee.callback', ['state' => 'x', 'code' => 'y']))->assertForbidden();
    }

    public function test_the_connect_permission_is_seeded(): void
    {
        $this->assertTrue(DB::table('permissions')->where('slug', 'channels.connect')->exists());
    }
}
