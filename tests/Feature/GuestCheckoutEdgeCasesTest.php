<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Buying without an account: same price and stock rules as signed-in shoppers. */
class GuestCheckoutEdgeCasesTest extends TestCase
{
    use DatabaseTransactions;

    private function checkout(array $items, array $extra = [], ?string $token = null)
    {
        $request = $token ? $this->withToken($token) : $this;

        return $request->postJson('/api/v1/checkout', [
            'items' => $items,
            'shipping_address' => [
                'firstName' => 'Guest', 'lastName' => 'Buyer', 'email' => 'guest@example.com',
                'phone' => '+38970000002', 'address' => 'Street 2', 'city' => 'Tetovo', 'zip' => '1200',
            ],
            'payment_method' => 'cod',
        ] + $extra);
    }

    private function product(array $attrs = []): Product
    {
        return Product::factory()->create($attrs + ['price' => 700, 'stylist_price' => 400, 'quantity' => 10]);
    }

    #[Test]
    public function a_guest_order_pays_the_shop_price_and_takes_stock(): void
    {
        $product = $this->product();

        $this->checkout([['product_id' => $product->id, 'qty' => 2]])->assertCreated();

        $this->assertDatabaseHas('items', ['product_id' => $product->id, 'price' => 700, 'quantity' => 2]);
        $this->assertSame(8, (int) $product->fresh()->quantity);
        $this->assertNull(Order::latest('id')->firstOrFail()->user_id);
    }

    #[Test]
    public function a_guest_cannot_buy_what_guests_cannot_see(): void
    {
        $salonOnly = $this->product(['stylist_only' => true, 'visible_to_guests' => false, 'visible_to_customers' => false]);
        $hidden = $this->product(['visible_to_guests' => false]);

        $this->checkout([['product_id' => $salonOnly->id, 'qty' => 1]])->assertStatus(422);
        $this->checkout([['product_id' => $hidden->id, 'qty' => 1]])->assertStatus(422);

        $this->assertSame(10, (int) $salonOnly->fresh()->quantity);
        $this->assertSame(10, (int) $hidden->fresh()->quantity);
    }

    #[Test]
    public function a_guest_cannot_order_more_than_the_stock(): void
    {
        $product = $this->product(['quantity' => 2]);

        $this->checkout([['product_id' => $product->id, 'qty' => 3]])->assertStatus(422);

        $this->assertSame(2, (int) $product->fresh()->quantity);
    }

    #[Test]
    public function a_guest_has_no_store_credit_to_spend(): void
    {
        $product = $this->product();

        $this->checkout([['product_id' => $product->id, 'qty' => 1]], ['use_store_credit' => true])->assertCreated();

        $this->assertEquals(0, (float) (Order::latest('id')->firstOrFail()->store_credit_used ?? 0));
    }

    #[Test]
    public function an_expired_sign_in_is_not_quietly_turned_into_a_guest_order(): void
    {
        $product = $this->product();

        $this->checkout([['product_id' => $product->id, 'qty' => 1]], [], '99|expired-or-made-up')
            ->assertStatus(401);

        $this->assertSame(10, (int) $product->fresh()->quantity);
    }

    #[Test]
    public function a_signed_in_checkout_is_saved_on_that_account(): void
    {
        $user = User::factory()->create();
        $product = $this->product();

        $this->checkout([['product_id' => $product->id, 'qty' => 1]], [], $user->createToken('t')->plainTextToken)
            ->assertCreated();

        $this->assertSame($user->id, Order::latest('id')->firstOrFail()->user_id);
    }

    #[Test]
    public function a_stylist_checking_out_pays_the_salon_price(): void
    {
        $stylist = User::factory()->create(['role' => User::ROLE_STYLIST, 'is_stylist' => true]);
        $product = $this->product(['visible_to_stylists' => true]);

        $this->checkout([['product_id' => $product->id, 'qty' => 1]], [], $stylist->createToken('t')->plainTextToken)
            ->assertCreated();

        $this->assertDatabaseHas('items', ['product_id' => $product->id, 'price' => 400]);
    }

    #[Test]
    public function checkout_needs_a_full_address(): void
    {
        $product = $this->product();

        foreach (['firstName', 'lastName', 'email', 'phone', 'address', 'city', 'zip'] as $field) {
            $address = [
                'firstName' => 'G', 'lastName' => 'B', 'email' => 'g@example.com',
                'phone' => '+38970000003', 'address' => 'S 1', 'city' => 'Skopje', 'zip' => '1000',
            ];
            unset($address[$field]);

            $this->postJson('/api/v1/checkout', [
                'items' => [['product_id' => $product->id, 'qty' => 1]],
                'shipping_address' => $address,
                'payment_method' => 'cod',
            ])->assertStatus(422)->assertJsonValidationErrors(['shipping_address.' . $field]);
        }

        $this->assertSame(10, (int) $product->fresh()->quantity);
    }

    #[Test]
    public function a_bad_email_or_very_long_text_is_refused(): void
    {
        $product = $this->product();

        $this->postJson('/api/v1/checkout', [
            'items' => [['product_id' => $product->id, 'qty' => 1]],
            'shipping_address' => [
                'firstName' => 'G', 'lastName' => 'B', 'email' => 'not-an-email',
                'phone' => '+38970000003', 'address' => 'S 1', 'city' => 'Skopje', 'zip' => '1000',
            ],
        ])->assertStatus(422);

        $this->checkout([['product_id' => $product->id, 'qty' => 1]], ['custom_message' => str_repeat('a', 1001)])
            ->assertStatus(422);
    }

    #[Test]
    public function guest_checkout_is_limited_to_ten_orders_a_minute(): void
    {
        $product = $this->product(['quantity' => 100]);

        for ($i = 0; $i < 10; $i++) {
            $this->checkout([['product_id' => $product->id, 'qty' => 1]])->assertCreated();
        }

        $this->checkout([['product_id' => $product->id, 'qty' => 1]])->assertStatus(429);
        $this->assertSame(90, (int) $product->fresh()->quantity);
    }
}
