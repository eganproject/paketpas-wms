<?php

namespace Tests\Feature\Admin;

use App\Billing\ModuleAccess;
use App\Models\AppSetting;
use App\Models\ModuleSettingChange;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\ModuleDefinition;
use App\Modules\ModuleRegistry;
use App\Modules\ModuleSettings;
use App\Modules\Setting;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ModuleSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
    }

    public function test_core_definitions_are_discovered_with_existing_keys(): void
    {
        $registry = app(ModuleRegistry::class);

        $this->assertNotNull($registry->find('orders'));
        $this->assertNotNull($registry->setting(AppSetting::NORMAL_SHIP_DAYS));
        $this->assertNotNull($registry->setting(AppSetting::ATTENDANCE_REQUIRE_SELFIE));
        $this->assertArrayHasKey('cost', $registry->fieldGroups());
        $this->assertArrayHasKey('selling_price', $registry->fieldGroups());
    }

    public function test_defaults_match_the_old_app_setting_defaults(): void
    {
        $this->actingAs($this->admin);

        $this->assertSame(2, module_setting(AppSetting::NORMAL_SHIP_DAYS));
        $this->assertSame(14, module_setting(AppSetting::SUPPLIER_RETURN_ALERT_DAYS));
        $this->assertTrue(module_setting(AppSetting::ATTENDANCE_REQUIRE_SELFIE));
        $this->assertFalse(module_setting(AppSetting::ATTENDANCE_ALLOW_OUTSIDE));
        $this->assertSame('both', module_setting(AppSetting::ATTENDANCE_DEFAULT_METHOD));
    }

    public function test_settings_are_read_with_one_query_and_direct_writes_refresh_the_cache(): void
    {
        $this->actingAs($this->admin);
        AppSetting::get(AppSetting::NORMAL_SHIP_DAYS);

        \Illuminate\Support\Facades\DB::enableQueryLog();
        foreach (app(ModuleRegistry::class)->all() as $definition) {
            foreach ($definition->settings() as $setting) {
                module_setting($setting->key);
            }
        }
        $settingQueries = collect(\Illuminate\Support\Facades\DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'app_settings'));
        $this->assertCount(0, $settingQueries, 'Setelan dibaca dari cache satu peta, bukan satu query per kunci.');

        AppSetting::query()->updateOrCreate(['key' => AppSetting::NORMAL_SHIP_DAYS], ['value' => '7']);
        $this->assertSame(7, AppSetting::normalShipDays());

        AppSetting::query()->whereKey(AppSetting::NORMAL_SHIP_DAYS)->first()->delete();
        $this->assertSame(2, AppSetting::normalShipDays());
    }

    public function test_page_lists_modules_and_update_saves_casts_and_logs(): void
    {
        $this->actingAs($this->admin)
            ->getJson(route('admin.settings.index'), ['X-Paketpas-Client' => 'next'])
            ->assertOk()
            ->assertJsonPath('data.modules.0.key', 'orders')
            ->assertJsonPath('data.modules.0.settings.0.value', 2);

        $this->actingAs($this->admin)
            ->put(route('admin.settings.update', 'orders'), ['settings' => ['orders.normal_ship_days' => '5']])
            ->assertRedirect(route('admin.settings.index'));

        $this->assertSame(5, module_setting('orders.normal_ship_days'));
        $this->assertSame(5, AppSetting::normalShipDays());

        $change = ModuleSettingChange::sole();
        $this->assertSame('orders', $change->module);
        $this->assertSame('2', $change->old_value);
        $this->assertSame('5', $change->new_value);
        $this->assertSame($this->admin->id, $change->user_id);

        // Nilai sama: tidak dicatat dua kali.
        $this->actingAs($this->admin)
            ->put(route('admin.settings.update', 'orders'), ['settings' => ['orders.normal_ship_days' => 5]]);
        $this->assertSame(1, ModuleSettingChange::count());
    }

    public function test_update_validates_range_and_rejects_unknown_keys(): void
    {
        $this->actingAs($this->admin)
            ->put(route('admin.settings.update', 'orders'), ['settings' => ['orders.normal_ship_days' => 99]])
            ->assertSessionHasErrors('orders__normal_ship_days');

        $this->actingAs($this->admin)
            ->put(route('admin.settings.update', 'orders'), ['settings' => ['attendance.require_selfie' => true]])
            ->assertSessionHasErrors('settings');

        $this->actingAs($this->admin)
            ->put(route('admin.settings.update', 'tidak-ada'), ['settings' => ['x.y' => 1]])
            ->assertNotFound();

        $this->assertSame(2, AppSetting::normalShipDays());
    }

    public function test_staff_without_permission_cannot_view_or_update(): void
    {
        $staff = User::factory()->create(['role_id' => Role::where('slug', 'staff-gudang')->value('id')]);

        $this->actingAs($staff)->get(route('admin.settings.index'))->assertForbidden();
        $this->actingAs($staff)
            ->put(route('admin.settings.update', 'orders'), ['settings' => ['orders.normal_ship_days' => 3]])
            ->assertForbidden();
    }

    public function test_view_only_user_sees_settings_but_cannot_save(): void
    {
        $role = Role::create(['name' => 'Pengamat', 'slug' => 'pengamat']);
        $role->permissions()->sync(\App\Models\Permission::where('slug', 'settings.view')->pluck('id'));
        $user = User::factory()->create(['role_id' => $role->id]);

        $this->actingAs($user)
            ->getJson(route('admin.settings.index'), ['X-Paketpas-Client' => 'next'])
            ->assertOk()
            ->assertJsonPath('data.modules.0.can_update', false);

        $this->actingAs($user)
            ->put(route('admin.settings.update', 'orders'), ['settings' => ['orders.normal_ship_days' => 3]])
            ->assertForbidden();
    }

    public function test_module_closed_by_saas_owner_hides_and_locks_its_settings(): void
    {
        Tenant::query()->whereKey(1)->update(['module_overrides' => json_encode([ModuleAccess::ATTENDANCE => false])]);
        app(ModuleAccess::class)->forget();

        $keys = collect($this->actingAs($this->admin)
            ->getJson(route('admin.settings.index'), ['X-Paketpas-Client' => 'next'])
            ->json('data.modules'))->pluck('key');

        $this->assertContains('orders', $keys);
        $this->assertNotContains('attendance', $keys);

        $this->actingAs($this->admin)
            ->put(route('admin.settings.update', 'attendance'), ['settings' => ['attendance.require_selfie' => false]])
            ->assertForbidden();
        $this->assertTrue(module_setting('attendance.require_selfie'));
    }

    public function test_settings_are_per_tenant(): void
    {
        $this->actingAs($this->admin)
            ->put(route('admin.settings.update', 'orders'), ['settings' => ['orders.normal_ship_days' => 7]]);

        $other = Tenant::create(['name' => 'Toko Lain', 'slug' => 'toko-lain', 'is_active' => true]);
        app(\App\Tenancy\TenantContext::class)->run($other->id, function () {
            $this->assertSame(2, module_setting('orders.normal_ship_days'));
        });
        $this->assertSame(7, module_setting('orders.normal_ship_days'));
    }

    public function test_requires_falls_back_to_default_while_parent_is_off(): void
    {
        app(ModuleRegistry::class)->register(new class extends ModuleDefinition
        {
            public function key(): string
            {
                return 'contoh';
            }

            public function label(): string
            {
                return 'Contoh';
            }

            public function settings(): array
            {
                return [
                    Setting::boolean('contoh.bpjs', 'Pakai BPJS')->default(false),
                    Setting::decimal('contoh.tarif', 'Tarif')->default(4)->min(0)->max(100)->suffix('%')->requires('contoh.bpjs'),
                    Setting::select('contoh.metode', 'Metode', ['gross' => 'Gross', 'net' => 'Net']),
                ];
            }
        });

        $this->actingAs($this->admin);
        $settings = app(ModuleSettings::class);
        $definition = app(ModuleRegistry::class)->find('contoh');

        $settings->put($definition, ['contoh.tarif' => 3.5], $this->admin);
        $this->assertSame(4.0, module_setting('contoh.tarif'));

        $settings->put($definition, ['contoh.bpjs' => true], $this->admin);
        $this->assertSame(3.5, module_setting('contoh.tarif'));
        $this->assertSame('gross', module_setting('contoh.metode'));

        $this->expectException(ValidationException::class);
        $settings->put($definition, ['contoh.metode' => 'lain'], $this->admin);
    }

    public function test_corrupt_stored_value_is_clamped_or_defaulted(): void
    {
        $this->actingAs($this->admin);
        AppSetting::put('orders.normal_ship_days', '500');
        $this->assertSame(30, module_setting('orders.normal_ship_days'));

        AppSetting::put('orders.normal_ship_days', 'abc');
        $this->assertSame(2, module_setting('orders.normal_ship_days'));
    }
}
