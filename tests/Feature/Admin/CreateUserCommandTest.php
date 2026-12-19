<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Tenancy\TenantScope;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CreateUserCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    private function find(string $email): ?User
    {
        return User::query()->withoutGlobalScope(TenantScope::class)->where('email', $email)->first();
    }

    public function test_it_creates_a_super_admin_and_platform_admin_without_touching_the_default_admin(): void
    {
        $before = $this->find('admin@paketpas.test')->password;

        $this->assertSame(0, Artisan::call('user:create', [
            'email' => 'Pemilik@Contoh.test', '--name' => 'Pemilik', '--platform-admin' => true, '--password' => 'rahasia-123',
        ]));

        $user = $this->find('pemilik@contoh.test');
        $this->assertNotNull($user);
        $this->assertSame(1, (int) $user->tenant_id);
        $this->assertSame('super-admin', $user->role->slug);
        $this->assertTrue($user->isPlatformAdmin());
        $this->assertTrue((bool) $user->is_active);
        $this->assertTrue(Hash::check('rahasia-123', $user->password));
        $this->assertSame($before, $this->find('admin@paketpas.test')->password);

        $this->post('/login', ['email' => 'pemilik@contoh.test', 'password' => 'rahasia-123']);
        $this->assertAuthenticatedAs($user);
    }

    public function test_it_generates_a_password_and_keeps_it_on_rerun_unless_asked(): void
    {
        Artisan::call('user:create', ['email' => 'staf@contoh.test', '--role' => 'admin']);
        $this->assertStringContainsString('Sandi sementara', Artisan::output());
        $hash = $this->find('staf@contoh.test')->password;

        $this->assertSame(0, Artisan::call('user:create', ['email' => 'staf@contoh.test', '--role' => 'super-admin']));
        $user = $this->find('staf@contoh.test');
        $this->assertSame($hash, $user->password);
        $this->assertSame('super-admin', $user->role->slug);

        Artisan::call('user:create', ['email' => 'staf@contoh.test', '--reset-password' => true]);
        $this->assertNotSame($hash, $this->find('staf@contoh.test')->password);
    }

    public function test_it_rejects_an_unknown_role_or_tenant(): void
    {
        $this->assertSame(1, Artisan::call('user:create', ['email' => 'x@contoh.test', '--role' => 'tidak-ada']));
        $this->assertSame(1, Artisan::call('user:create', ['email' => 'x@contoh.test', '--tenant' => 99]));
        $this->assertNull($this->find('x@contoh.test'));
    }
}
