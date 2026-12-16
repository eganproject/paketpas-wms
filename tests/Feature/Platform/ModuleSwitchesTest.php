<?php

namespace Tests\Feature\Platform;

use App\Billing\ModuleAccess;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\Feature\Billing\InteractsWithBilling;
use Tests\TestCase;

/**
 * Saklar modul di dashboard pemilik benar-benar terhubung: untuk SETIAP modul
 * di ModuleAccess::MODULES, mematikannya dari halaman Klien menutup hak akses,
 * menu, semua halaman GET modul itu, dan status di sesi klien; menyalakannya
 * membuka semuanya lagi. Modul baru otomatis ikut teruji di sini.
 */
class ModuleSwitchesTest extends TestCase
{
    use InteractsWithBilling;
    use RefreshDatabase;

    private User $platform;

    private Tenant $client;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->platform = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $this->platform->forceFill(['is_platform_admin' => true])->save();

        $this->client = $this->makeTenant('klien-modul');
        $this->owner = $this->as($this->client, function () {
            $role = Role::create(['name' => 'Pemilik', 'slug' => 'super-admin', 'is_super_admin' => true]);

            return User::factory()->create(['email' => 'owner@klien-modul.test', 'role_id' => $role->id]);
        });
    }

    /** @param array<string, string> $modes */
    private function setModules(array $modes): void
    {
        $this->actingAs($this->platform)->json('PUT', "/admin/platform/tenants/{$this->client->id}", [
            'name' => $this->client->name,
            'is_active' => true,
            'modules' => $modes,
        ], ['X-Paketpas-Client' => 'next'])->assertOk();
        app(ModuleAccess::class)->forget();
    }

    /** Halaman GET tanpa parameter yang milik modul ini (lewat middleware module: atau can:). */
    private function moduleRoutes(string $module): array
    {
        return collect(RouteFacade::getRoutes()->getRoutes())
            ->filter(fn (Route $route) => in_array('GET', $route->methods(), true)
                && str_starts_with($route->uri(), 'admin/')
                && ! str_contains($route->uri(), '{')
                && collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && (
                    str_starts_with($m, 'module:'.$module)
                    || (str_starts_with($m, 'can:') && ModuleAccess::moduleForAbility(substr($m, 4)) === $module)
                )))
            ->map(fn (Route $route) => '/'.$route->uri())
            ->values()
            ->all();
    }

    private function clientSession(): array
    {
        return $this->actingAs($this->owner)->getJson('/admin/frontend/session', ['X-Paketpas-Client' => 'next'])->assertOk()->json();
    }

    public function test_every_module_switch_closes_and_reopens_permissions_menus_and_pages(): void
    {
        $this->assertGreaterThanOrEqual(7, count(ModuleAccess::codes()), 'Absensi, penggajian, multi gudang, bahan baku, pembelian, produksi, akuntansi.');
        $all = collect(ModuleAccess::codes());

        foreach (ModuleAccess::codes() as $module) {
            $routes = $this->moduleRoutes($module);
            $this->assertNotEmpty($routes, "Modul {$module} tidak punya satu pun halaman yang dijaga module:/can:.");
            $abilities = Permission::query()->pluck('slug')->filter(fn ($slug) => ModuleAccess::moduleForAbility($slug) === $module)->values();
            $this->assertNotEmpty($abilities, "Modul {$module} tidak punya hak akses terdaftar.");

            // MATI: semua modul lain dinyalakan supaya yang teruji hanya saklar ini.
            $this->setModules($all->mapWithKeys(fn ($c) => [$c => $c === $module ? ModuleAccess::OVERRIDE_OFF : ModuleAccess::OVERRIDE_ON])->all());
            $session = $this->clientSession();
            $state = collect($session['modules'])->firstWhere('code', $module);
            $this->assertFalse($state['enabled'], "{$module}: sesi klien masih menyebut terbuka.");
            $this->assertSame([], array_values(array_intersect($abilities->all(), $session['permissions'])), "{$module}: hak akses masih terbuka untuk Super Admin klien.");
            $hrefs = collect($session['navigation'])->flatMap(fn ($s) => collect($s['items'])->flatMap(fn ($i) => array_merge([$i['href']], array_column($i['tabs'], 'href'))))
                ->map(fn ($h) => parse_url($h, PHP_URL_PATH))->all();

            foreach ($routes as $uri) {
                $this->actingAs($this->owner)->getJson($uri, ['X-Paketpas-Client' => 'next'])
                    ->assertForbidden();
                $this->assertNotContains($uri, $hrefs, "{$module}: menu {$uri} masih tampil.");
            }

            // NYALA: halaman terbuka lagi (bukan 403, bukan galat server).
            $this->setModules($all->mapWithKeys(fn ($c) => [$c => ModuleAccess::OVERRIDE_ON])->all());
            $this->assertTrue(collect($this->clientSession()['modules'])->firstWhere('code', $module)['enabled']);

            foreach ($routes as $uri) {
                $status = $this->actingAs($this->owner)->getJson($uri, ['X-Paketpas-Client' => 'next'])->getStatusCode();
                $this->assertTrue($status < 500 && $status !== 403, "{$module}: {$uri} tetap {$status} setelah modul dinyalakan.");
            }
        }
    }

    public function test_required_module_closes_dependents_and_owner_sees_it(): void
    {
        foreach (ModuleAccess::catalog() as $module) {
            foreach ($module['requires'] as $required) {
                $this->setModules([$module['code'] => ModuleAccess::OVERRIDE_ON, $required => ModuleAccess::OVERRIDE_OFF]);

                $this->assertFalse(app(ModuleAccess::class)->enabled($this->client->id, $module['code']),
                    "{$module['code']} harus ikut tertutup bila {$required} mati.");
                $detail = $this->actingAs($this->platform)->getJson("/admin/platform/tenants/{$this->client->id}", ['X-Paketpas-Client' => 'next'])->json('data.modules');
                $this->assertFalse($detail[$module['code']]['enabled'], 'Dashboard pemilik menampilkan status akhir, bukan hanya setelan.');
                $this->assertSame('on', $detail[$module['code']]['source']);
            }
        }

        $this->assertContains(ModuleAccess::ATTENDANCE, collect(ModuleAccess::catalog())->firstWhere('code', 'payroll')['requires'] ?? []);
    }

    public function test_plan_controls_modules_when_left_on_follow_plan(): void
    {
        $plan = $this->plan(['modules' => [ModuleAccess::MATERIALS, ModuleAccess::PRODUCTION]]);
        $this->subscribe($this->client, $plan);
        $this->setModules(collect(ModuleAccess::codes())->mapWithKeys(fn ($c) => [$c => ModuleAccess::OVERRIDE_PLAN])->all());

        $access = app(ModuleAccess::class);
        $access->forget();

        foreach (ModuleAccess::codes() as $code) {
            $this->assertSame(in_array($code, [ModuleAccess::MATERIALS, ModuleAccess::PRODUCTION], true), $access->enabled($this->client->id, $code), $code);
        }

        $overview = $this->actingAs($this->platform)->getJson('/admin/platform/overview', ['X-Paketpas-Client' => 'next'])->json('data.moduleUsage');
        $this->assertSame(1, collect($overview)->firstWhere('code', ModuleAccess::MATERIALS)['tenants'], 'Hanya klien ini; tenant milik admin platform tidak dihitung.');
        $this->assertSame(0, collect($overview)->firstWhere('code', ModuleAccess::PURCHASING)['tenants']);
    }
}
