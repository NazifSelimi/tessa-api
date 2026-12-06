<?php

namespace Tests\Feature;

use App\Events\OrderPlaced;
use App\Models\DistributorCode;
use App\Models\Order;
use App\Models\OrderInfo;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Admin and stylist dashboards, and order paths that only happen when something goes wrong. */
class DashboardsAndOrderEdgeCasesTest extends TestCase
{
    use DatabaseTransactions;

    private function as(User $user)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('t')->plainTextToken);
    }

    #[Test]
    public function the_admin_dashboard_names_each_recent_order(): void
    {
        $guest = Order::factory()->create(['user_id' => null, 'total' => 500]);
        OrderInfo::create(['order_id' => $guest->id, 'first_name' => 'Zzinfo', 'last_name' => 'Name', 'email' => 'i@example.com', 'phone' => '070', 'address' => 'S', 'city' => 'C', 'postal_code' => '1', 'country' => 'MK']);
        $account = Order::factory()->create(['user_id' => User::factory()->create(['first_name' => 'Zzuser', 'last_name' => 'Name'])->id]);
        $nobody = Order::factory()->create(['user_id' => null]);
        $cancelled = Order::factory()->create(['status' => Order::STATUS_CANCELLED, 'total' => 99999]);

        $data = $this->as(User::factory()->create(['role' => User::ROLE_ADMIN]))->getJson('/api/v1/admin/dashboard')->assertOk()->json('data');

        $names = collect($data['recentOrders'])->pluck('userName', 'id');
        $this->assertSame('Zzinfo Name', $names[(string) $guest->id]);
        $this->assertSame('Zzuser Name', $names[(string) $account->id]);
        $this->assertSame('Unknown', $names[(string) $nobody->id]);
        $this->assertArrayHasKey((string) $cancelled->id, $names->all());
        $this->assertArrayHasKey('todo', $data);
        $this->assertSame(
            round((float) Order::where('status', '!=', Order::STATUS_CANCELLED)->sum('total'), 2),
            round((float) $data['totalRevenue'], 2),
            'cancelled orders are not revenue'
        );
    }

    #[Test]
    public function the_stylist_dashboard_shows_only_their_own_numbers(): void
    {
        $stylist = User::factory()->create(['role' => User::ROLE_STYLIST, 'is_stylist' => true]);
        DistributorCode::factory()->create(['created_by' => $stylist->id]);
        DistributorCode::factory()->create(['created_by' => $stylist->id, 'used' => true]);
        DistributorCode::factory()->create();
        Order::factory()->create(['user_id' => $stylist->id, 'total' => 1200.5]);
        Order::factory()->create(['total' => 777]);

        $data = $this->as($stylist)->getJson('/api/v1/stylist/dashboard')->assertOk()->json('data');

        $this->assertSame(2, $data['totalCodes']);
        $this->assertSame(1, $data['usedCodes']);
        $this->assertSame(1, $data['totalOrders']);
        $this->assertSame('1,200.50', $data['totalSpent']);
        $this->assertCount(1, $data['recentOrders']);

        $this->as(User::factory()->create())->getJson('/api/v1/stylist/dashboard')->assertForbidden();
    }

    #[Test]
    public function a_failing_order_notification_does_not_lose_the_order(): void
    {
        Event::listen(OrderPlaced::class, fn () => throw new \RuntimeException('mail down'));
        $product = Product::factory()->create(['price' => 400, 'quantity' => 5]);

        $this->as(User::factory()->create())->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'qty' => 1]],
            'shipping_address' => ['firstName' => 'A', 'lastName' => 'B', 'email' => 'a@example.com', 'phone' => '070', 'address' => 'S', 'city' => 'C', 'zip' => '1'],
        ])->assertCreated();

        $this->assertSame(4, (int) $product->fresh()->quantity);
    }

    #[Test]
    public function a_cancel_that_races_another_cancel_returns_the_stock_once(): void
    {
        $product = Product::factory()->create(['price' => 400, 'quantity' => 5]);
        $user = User::factory()->create();
        $id = $this->as($user)->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'qty' => 2]],
            'shipping_address' => ['firstName' => 'A', 'lastName' => 'B', 'email' => 'a@example.com', 'phone' => '070', 'address' => 'S', 'city' => 'C', 'zip' => '1'],
        ])->assertCreated()->json('data.id');

        $stale = Order::findOrFail($id);          // the second request read the order...
        app(OrderService::class)->cancelOrder(Order::findOrFail($id)); // ...while the first cancelled it

        $result = app(OrderService::class)->cancelOrder($stale);

        $this->assertSame(Order::STATUS_CANCELLED, $result->status);
        $this->assertSame(5, (int) $product->fresh()->quantity);
    }

    #[Test]
    public function a_cancel_after_the_admin_shipped_is_refused(): void
    {
        $product = Product::factory()->create(['price' => 400, 'quantity' => 5]);
        $user = User::factory()->create();
        $id = $this->as($user)->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'qty' => 1]],
            'shipping_address' => ['firstName' => 'A', 'lastName' => 'B', 'email' => 'a@example.com', 'phone' => '070', 'address' => 'S', 'city' => 'C', 'zip' => '1'],
        ])->assertCreated()->json('data.id');

        $stale = Order::findOrFail($id);
        Order::whereKey($id)->update(['status' => Order::STATUS_SHIPPED]);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(OrderService::class)->cancelOrder($stale);
    }
}
