<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AjaxNavigationTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
    }

    public function test_search_filter_narrows_the_result_set(): void
    {
        User::factory()->create(['name' => 'Rina Wijaya']);
        User::factory()->create(['name' => 'Budi Santoso']);

        $response = $this->actingAs($this->admin)
            ->withHeader('X-Page-Fragment', '1')
            ->get(route('admin.users.index', ['search' => 'Rina']));

        $response->assertOk()
            ->assertSee('Rina Wijaya')
            ->assertDontSee('Budi Santoso');
    }
}
