<?php

namespace Tests\Feature\Admin;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserPermissionOverrideTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $this->staff = User::factory()->create(['role_id' => Role::where('slug', 'staff-gudang')->value('id')]);
    }

    private function id(string $slug): int
    {
        return (int) Permission::where('slug', $slug)->value('id');
    }

    public function test_override_adds_and_removes_permissions(): void
    {
        $this->assertFalse($this->staff->can('suppliers.delete'));
        $this->assertTrue($this->staff->can('dashboard.view'));

        $this->actingAs($this->admin)
            ->put(route('admin.users.permissions.update', $this->staff), ['overrides' => [
                ['permission_id' => $this->id('suppliers.delete'), 'allowed' => true],
                ['permission_id' => $this->id('dashboard.view'), 'allowed' => false],
            ]])
            ->assertRedirect(route('admin.users.edit', $this->staff));

        $staff = $this->staff->fresh();
        $this->assertTrue($staff->can('suppliers.delete'));
        $this->assertFalse($staff->can('dashboard.view'));

        // Kosongkan: kembali ikut peran.
        $this->actingAs($this->admin)
            ->put(route('admin.users.permissions.update', $this->staff), ['overrides' => []]);
        $staff = $this->staff->fresh();
        $this->assertFalse($staff->can('suppliers.delete'));
        $this->assertTrue($staff->can('dashboard.view'));
    }

    public function test_session_reports_effective_permissions(): void
    {
        $this->staff->permissionOverrides()->sync([$this->id('fields.cost') => ['allowed' => true]]);

        $permissions = $this->actingAs($this->staff->fresh())->getJson(route('admin.frontend.session'))->json('permissions');

        $this->assertContains('fields.cost', $permissions);
    }

    public function test_actor_cannot_grant_or_revoke_what_they_do_not_hold(): void
    {
        $manager = Role::create(['name' => 'Manajer', 'slug' => 'manajer']);
        $manager->permissions()->sync(Permission::whereIn('slug', ['users.view', 'users.update', 'permissions.update', 'dashboard.view'])->pluck('id'));
        $actor = User::factory()->create(['role_id' => $manager->id]);

        $this->actingAs($actor)
            ->put(route('admin.users.permissions.update', $this->staff), ['overrides' => [
                ['permission_id' => $this->id('fields.profit'), 'allowed' => true],
            ]])
            ->assertSessionHas('error');
        $this->assertFalse($this->staff->fresh()->can('fields.profit'));

        // Yang ia punya boleh.
        $this->actingAs($actor)
            ->put(route('admin.users.permissions.update', $this->staff), ['overrides' => [
                ['permission_id' => $this->id('dashboard.view'), 'allowed' => false],
            ]])
            ->assertSessionHas('success');
        $this->assertFalse($this->staff->fresh()->can('dashboard.view'));
    }

    public function test_actor_cannot_grant_themself_more_through_overrides(): void
    {
        $manager = Role::create(['name' => 'Manajer', 'slug' => 'manajer']);
        $manager->permissions()->sync(Permission::whereIn('slug', ['users.view', 'users.update', 'permissions.update'])->pluck('id'));
        $actor = User::factory()->create(['role_id' => $manager->id]);

        $this->actingAs($actor)
            ->put(route('admin.users.permissions.update', $actor), ['overrides' => [
                ['permission_id' => $this->id('users.delete'), 'allowed' => true],
            ]])
            ->assertSessionHas('error');
        $this->assertFalse($actor->fresh()->can('users.delete'));
    }

    public function test_requires_permissions_update_and_super_admin_is_untouchable(): void
    {
        $plain = Role::create(['name' => 'Ubah User', 'slug' => 'ubah-user']);
        $plain->permissions()->sync(Permission::whereIn('slug', ['users.view', 'users.update'])->pluck('id'));
        $actor = User::factory()->create(['role_id' => $plain->id]);

        $this->actingAs($actor)
            ->put(route('admin.users.permissions.update', $this->staff), ['overrides' => []])
            ->assertForbidden();

        $this->actingAs($this->admin)
            ->put(route('admin.users.permissions.update', $this->admin), ['overrides' => [
                ['permission_id' => $this->id('dashboard.view'), 'allowed' => false],
            ]])
            ->assertSessionHas('error');
        $this->assertTrue($this->admin->fresh()->can('dashboard.view'));
    }

    public function test_override_cannot_open_a_module_closed_by_the_plan(): void
    {
        \App\Models\Tenant::query()->whereKey(1)->update(['module_overrides' => json_encode(['attendance' => false])]);
        app(\App\Billing\ModuleAccess::class)->forget();

        $this->staff->permissionOverrides()->sync([$this->id('attendance.view') => ['allowed' => true]]);
        $this->assertFalse($this->staff->fresh()->can('attendance.view'));
    }

    public function test_edit_page_sends_override_data(): void
    {
        $this->actingAs($this->admin)
            ->getJson(route('admin.users.edit', $this->staff), ['X-Paketpas-Client' => 'next'])
            ->assertOk()
            ->assertJsonPath('data.canManagePermissions', true)
            ->assertJsonStructure(['data' => ['permissionGroups', 'rolePermissionIds', 'overrides', 'grantablePermissionIds']]);
    }
}
