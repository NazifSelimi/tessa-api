<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Route as RouteFacade;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Calls every GET page of the API (without {placeholders}) with odd paging and
 * search values, as a guest, customer, stylist and admin. None may crash (500):
 * a typo in a link or a curious visitor must get an answer or a clear refusal.
 */
class ListPagingSweepTest extends TestCase
{
    use DatabaseTransactions;

    private const ODD_QUERIES = [
        'per_page=abc',
        'per_page=-1',
        'per_page=0',
        'per_page=999999',
        'page=-5',
        'page=abc',
        'per_page[]=1',
        'search=%27%22%3B--',
        'sort=;drop',
        'q=' . 'x%00y',
    ];

    /** Skips routes that stream files, call outside services or need a signed link. */
    private const SKIP = ['export', 'download', 'pdf', 'sitemap', 'oauth', 'mcp', 'preview', 'backup', 'image', 'photo'];

    private function getRoutes(): array
    {
        $uris = [];
        foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();
            if (!in_array('GET', $route->methods(), true) || !str_starts_with($uri, 'api/') || str_contains($uri, '{')) {
                continue;
            }
            foreach (self::SKIP as $skip) {
                if (str_contains($uri, $skip)) {
                    continue 2;
                }
            }
            $uris[] = '/' . $uri;
        }

        return array_values(array_unique($uris));
    }

    private function crashesFor(?User $user): array
    {
        $token = $user?->createToken('t')->plainTextToken;
        $crashes = [];

        foreach ($this->getRoutes() as $uri) {
            foreach (self::ODD_QUERIES as $query) {
                $this->app['auth']->forgetGuards();
                $request = $token ? $this->withToken($token) : $this;
                $status = $request->getJson($uri . '?' . $query)->status();
                if ($status >= 500) {
                    $crashes[] = "$uri?$query -> $status";
                }
            }
        }

        return $crashes;
    }

    #[Test]
    public function no_page_crashes_for_a_guest(): void
    {
        $this->assertSame([], $this->crashesFor(null), implode("\n", $this->crashesFor(null)));
    }

    #[Test]
    public function no_page_crashes_for_a_customer(): void
    {
        $crashes = $this->crashesFor(User::factory()->create());
        $this->assertSame([], $crashes, implode("\n", $crashes));
    }

    #[Test]
    public function no_page_crashes_for_a_stylist(): void
    {
        $crashes = $this->crashesFor(User::factory()->create(['role' => User::ROLE_STYLIST, 'is_stylist' => true]));
        $this->assertSame([], $crashes, implode("\n", $crashes));
    }

    #[Test]
    public function no_page_crashes_for_an_admin(): void
    {
        $crashes = $this->crashesFor(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $this->assertSame([], $crashes, implode("\n", $crashes));
    }

    #[Test]
    public function a_huge_page_size_is_capped_on_admin_lists(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $token = $admin->createToken('t')->plainTextToken;
        $uncapped = [];

        foreach (['/api/v1/admin/orders', '/api/v1/admin/coupons', '/api/v1/admin/users', '/api/v1/stylist/orders'] as $uri) {
            $this->app['auth']->forgetGuards();
            $perPage = $this->withToken($token)->getJson($uri . '?per_page=999999')->json('meta.per_page');
            if ($perPage !== null && (int) $perPage > 200) {
                $uncapped[] = "$uri per_page=$perPage";
            }
        }

        $this->assertSame([], $uncapped, "Lists that load everything at once:\n" . implode("\n", $uncapped));
    }
}
