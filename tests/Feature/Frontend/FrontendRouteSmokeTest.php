<?php

namespace Tests\Feature\Frontend;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * Audit otomatis: setiap halaman admin tanpa parameter bisa dibuka oleh
 * tampilan Next.js dan menghasilkan JSON yang sah (bukan HTML, bukan 500).
 */
class FrontendRouteSmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_parameterless_admin_page_answers_json(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::where('email', 'admin@paketpas.test')->firstOrFail();
        $admin->forceFill(['is_platform_admin' => true])->save();

        $routes = collect(RouteFacade::getRoutes()->getRoutes())
            ->filter(fn (Route $route) => in_array('GET', $route->methods(), true)
                && str_starts_with($route->uri(), 'admin')
                && ! str_contains($route->uri(), '{'));

        $this->assertGreaterThan(40, $routes->count());
        $failures = [];

        foreach ($routes as $route) {
            $response = $this->actingAs($admin)->getJson('/'.$route->uri(), [
                'X-Paketpas-Client' => 'next',
                'X-Requested-With' => 'XMLHttpRequest',
            ]);

            $base = $response->baseResponse;

            if ($base instanceof BinaryFileResponse || $base instanceof StreamedResponse) {
                continue;
            }

            $status = $response->getStatusCode();
            $type = (string) $response->headers->get('Content-Type');

            // Unduhan (PDF, Excel) boleh; halaman HTML atau galat server tidak.
            if ($status >= 500 || str_contains($type, 'html')) {
                $failures[] = $route->uri().' → '.$status.' '.$type.' '.substr((string) $response->getContent(), 0, 300);
            }
        }

        $this->assertSame([], $failures, implode("\n", $failures));
    }
}
