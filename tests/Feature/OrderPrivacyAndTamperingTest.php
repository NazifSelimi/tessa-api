<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * One customer must never see or change another customer's order, and nothing a
 * shopper sends (prices, totals, hidden products, odd quantities) may change what
 * they pay or take stock that is not there.
 */
class OrderPrivacyAndTamperingTest extends TestCase
{
    use DatabaseTransactions;

    private function address(): array
    {
        return [
            'firstName' => 'Ana', 'lastName' => 'Test', 'email' => 'ana@example.com',
            'phone' => '+38970000001', 'address' => 'Street 1', 'city' => 'Skopje', 'zip' => '1000',
        ];
    }

    private function product(array $attrs = []): Product
    {
        return Product::factory()->create($attrs + ['price' => 500, 'stylist_price' => 300, 'quantity' => 10]);
    }

    private function order(User $user, array $items, array $extra = [])
    {
        return $this->withToken($user->createToken('t')->plainTextToken)
            ->postJson('/api/v1/orders', ['items' => $items, 'shipping_address' => $this->address(), 'payment_method' => 'cod'] + $extra);
    }

    private function fresh(): void
    {
        $this->app['auth']->forgetGuards();
    }

    // ------------------------------------------------------------ privacy

    #[Test]
    public function a_customer_cannot_open_another_customers_order(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $orderId = $this->order($owner, [['product_id' => $this->product()->id, 'qty' => 1]])->assertCreated()->json('data.id');
        $this->fresh();

        $this->withToken($stranger->createToken('t')->plainTextToken)
            ->getJson('/api/v1/orders/' . $orderId)
            ->assertNotFound();
    }

    #[Test]
    public function a_customer_cannot_cancel_another_customers_order(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $product = $this->product();
        $orderId = $this->order($owner, [['product_id' => $product->id, 'qty' => 2]])->assertCreated()->json('data.id');
        $this->fresh();

        $this->withToken($stranger->createToken('t')->plainTextToken)
            ->postJson('/api/v1/orders/' . $orderId . '/cancel')
            ->assertNotFound();

        $this->assertSame(Order::STATUS_PENDING, Order::findOrFail($orderId)->status);
        $this->assertSame(8, (int) $product->fresh()->quantity);
    }

    #[Test]
    public function the_order_list_shows_only_my_orders(): void
    {
        $me = User::factory()->create();
        $other = User::factory()->create();
        $this->order($other, [['product_id' => $this->product()->id, 'qty' => 1]])->assertCreated();
        $this->fresh();
        $mine = $this->order($me, [['product_id' => $this->product()->id, 'qty' => 1]])->assertCreated()->json('data.id');
        $this->fresh();

        $ids = collect($this->withToken($me->createToken('t')->plainTextToken)->getJson('/api/v1/orders')->assertOk()->json('data'))
            ->pluck('id')->map(fn ($id) => (string) $id)->all();

        $this->assertSame([(string) $mine], $ids);
    }

    #[Test]
    public function guests_cannot_list_open_or_cancel_orders(): void
    {
        $this->getJson('/api/v1/orders')->assertStatus(401);
        $this->getJson('/api/v1/orders/1')->assertStatus(401);
        $this->postJson('/api/v1/orders/1/cancel')->assertStatus(401);
    }

    // ------------------------------------------------------------ tampering

    #[Test]
    public function prices_and_totals_sent_by_the_shopper_are_ignored(): void
    {
        $product = $this->product(['price' => 1200]);

        $response = $this->order(User::factory()->create(), [
            ['product_id' => $product->id, 'qty' => 2, 'price' => 1, 'unit_price' => 1, 'total' => 1],
        ], ['total' => 1, 'subtotal' => 1, 'discount' => 99999, 'shipping' => 0])->assertCreated();

        $order = Order::latest('id')->firstOrFail();
        $this->assertEquals(2400, (float) $response->json('data.subtotal'));
        $this->assertEquals(0, (float) $order->discount);
        $this->assertGreaterThanOrEqual(2400, (float) $order->total);
        $this->assertDatabaseHas('items', ['order_id' => $order->id, 'product_id' => $product->id, 'price' => 1200]);
    }

    #[Test]
    public function a_customer_pays_the_shop_price_not_the_salon_price(): void
    {
        $product = $this->product(['price' => 800, 'stylist_price' => 500]);

        $this->order(User::factory()->create(), [['product_id' => $product->id, 'qty' => 1]])->assertCreated();

        $this->assertDatabaseHas('items', ['product_id' => $product->id, 'price' => 800]);
    }

    #[Test]
    public function a_customer_cannot_order_a_salon_only_product(): void
    {
        $product = $this->product(['stylist_only' => true, 'visible_to_customers' => false, 'visible_to_guests' => false]);

        $this->order(User::factory()->create(), [['product_id' => $product->id, 'qty' => 1]])->assertStatus(422);

        $this->assertSame(10, (int) $product->fresh()->quantity);
    }

    #[Test]
    public function a_customer_cannot_order_a_product_hidden_from_customers(): void
    {
        $product = $this->product(['visible_to_customers' => false]);

        $this->order(User::factory()->create(), [['product_id' => $product->id, 'qty' => 1]])->assertStatus(422);

        $this->assertSame(10, (int) $product->fresh()->quantity);
    }

    #[Test]
    public function odd_quantities_are_refused(): void
    {
        $product = $this->product();
        $user = User::factory()->create();

        foreach ([0, -1, 1.5, 'two', null] as $qty) {
            $this->order($user, [['product_id' => $product->id, 'qty' => $qty]])->assertStatus(422);
            $this->fresh();
        }

        $this->assertSame(10, (int) $product->fresh()->quantity);
    }

    #[Test]
    public function a_huge_quantity_is_refused_and_takes_no_stock(): void
    {
        $product = $this->product(['quantity' => 3]);

        $this->order(User::factory()->create(), [['product_id' => $product->id, 'qty' => 2147483647]])->assertStatus(422);

        $this->assertSame(3, (int) $product->fresh()->quantity);
    }

    #[Test]
    public function the_same_product_twice_cannot_take_more_than_the_stock(): void
    {
        $product = $this->product(['quantity' => 5]);

        $response = $this->order(User::factory()->create(), [
            ['product_id' => $product->id, 'qty' => 3],
            ['product_id' => $product->id, 'qty' => 3],
        ]);

        $this->assertContains($response->status(), [422], 'two lines of 3 must not pass a stock of 5');
        $this->assertGreaterThanOrEqual(0, (int) $product->fresh()->quantity);
        $this->assertSame(5, (int) $product->fresh()->quantity);
    }

    #[Test]
    public function a_product_that_does_not_exist_is_refused(): void
    {
        $this->order(User::factory()->create(), [['product_id' => 999999999, 'qty' => 1]])
            ->assertStatus(422)->assertJsonValidationErrors(['items.0.product_id']);
    }

    #[Test]
    public function store_credit_never_makes_the_total_negative_or_appears_from_nowhere(): void
    {
        $product = $this->product(['price' => 300]);

        $this->order(User::factory()->create(), [['product_id' => $product->id, 'qty' => 1]], ['use_store_credit' => true])
            ->assertCreated();

        $order = Order::latest('id')->firstOrFail();
        $this->assertEquals(0, (float) ($order->store_credit_used ?? 0));
        $this->assertGreaterThan(0, (float) $order->total);
    }

    #[Test]
    public function an_unknown_coupon_gives_no_discount(): void
    {
        $product = $this->product(['price' => 1000]);

        $response = $this->order(User::factory()->create(), [['product_id' => $product->id, 'qty' => 1]], ['coupon_code' => 'FREE-EVERYTHING']);

        if ($response->status() === 201) {
            $this->assertEquals(0, (float) (Order::latest('id')->firstOrFail()->discount ?? 0));
        } else {
            $response->assertStatus(422);
        }
    }

    #[Test]
    public function cancelling_twice_returns_the_stock_only_once(): void
    {
        $user = User::factory()->create();
        $product = $this->product(['quantity' => 10]);
        $orderId = $this->order($user, [['product_id' => $product->id, 'qty' => 4]])->assertCreated()->json('data.id');
        $this->fresh();
        $token = $user->createToken('t')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/orders/' . $orderId . '/cancel')->assertOk();
        $this->fresh();
        $this->withToken($token)->postJson('/api/v1/orders/' . $orderId . '/cancel');

        $this->assertSame(10, (int) $product->fresh()->quantity);
    }
}
