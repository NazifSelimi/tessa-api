<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Walks every admin URL the API has (now and any added later) and checks that a
 * guest, a customer and a stylist are all turned away. A new admin route that
 * forgets its 'role:admin' guard fails this test.
 */
class AdminRoutesLockedTest extends TestCase
{
    use DatabaseTransactions;

    /** @return array<int, array{0: string, 1: string}> [method, uri] */
    private function adminRoutes(): array
    {
        $routes = [];

        foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            $uri = $route->uri();
            if (!str_starts_with($uri, 'api/') || !preg_match('#(^|/)admin(/|$)#', $uri)) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
                $routes[] = [$method, '/' . preg_replace('/\{[^}]+\}/', '1', $uri)];
            }
        }

        return $routes;
    }

    #[Test]
    public function there_are_admin_routes_to_check(): void
    {
        $this->assertGreaterThan(50, count($this->adminRoutes()), 'route discovery broke');
    }

    #[Test]
    public function every_admin_route_carries_the_admin_guard(): void
    {
        $missing = [];

        foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();
            if (!str_starts_with($uri, 'api/') || !preg_match('#(^|/)admin(/|$)#', $uri)) {
                continue;
            }
            $middleware = implode(',', $route->gatherMiddleware());
            if (!str_contains($middleware, 'role:admin') && !str_contains($middleware, 'signed')) {
                $missing[] = implode('|', $route->methods()) . ' ' . $uri . '  [' . $middleware . ']';
            }
        }

        $this->assertSame([], $missing, "Admin routes without role:admin:\n" . implode("\n", $missing));
    }

    #[Test]
    public function guests_are_turned_away_from_every_admin_route(): void
    {
        $let = [];
        foreach ($this->adminRoutes() as [$method, $uri]) {
            $status = $this->json($method, $uri)->status();
            if (!in_array($status, [401, 403, 404, 405, 429], true)) {
                $let[] = "$method $uri -> $status";
            }
        }

        $this->assertSame([], $let, "Guests got through:\n" . implode("\n", $let));
    }

    #[Test]
    public function customers_are_turned_away_from_every_admin_route(): void
    {
        $this->assertLockedFor(User::factory()->create(['role' => User::ROLE_USER]));
    }

    #[Test]
    public function stylists_are_turned_away_from_every_admin_route(): void
    {
        $this->assertLockedFor(User::factory()->create(['role' => User::ROLE_STYLIST, 'is_stylist' => true]));
    }

    private function assertLockedFor(User $user): void
    {
        $token = $user->createToken('t')->plainTextToken;
        $let = [];

        foreach ($this->adminRoutes() as [$method, $uri]) {
            $this->app['auth']->forgetGuards();
            $status = $this->withToken($token)->json($method, $uri)->status();
            if (!in_array($status, [403, 404, 405, 429], true)) {
                $let[] = "$method $uri -> $status";
            }
        }

        $this->assertSame([], $let, "Got through:\n" . implode("\n", $let));
    }
}
