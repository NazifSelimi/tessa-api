<?php

namespace Tests\Feature;

use App\Models\Bundle;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductFamily;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * "Салонска понуда: бои + подароци": 20 colours = brush, 30 = detangler, 40 = scissors,
 * 50 = Fiber Fix kit, 100 = all four. An earned gift costs 0 on its own line, whatever
 * the discount cap or profit floor; a gift that is not earned is charged.
 */
class SalonOfferGiftsTest extends TestCase
{
    use DatabaseTransactions;

    private User $stylist;
    private Product $shade;
    private array $gifts;
    private Bundle $deal;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::put('features', json_encode(['colour_deals' => true]));
        Setting::put('pricing.max_discount_percentage', 40);
        $this->stylist = User::factory()->create(['role' => User::ROLE_STYLIST]);

        $any = Product::factory()->create();
        $family = ProductFamily::create(['name' => 'Colours ' . Str::random(4), 'slug' => 'colours-' . Str::random(8), 'is_active' => true,
            'brand_id' => $any->brand_id, 'category_id' => $any->category_id]);
        $this->shade = $this->product(['product_family_id' => $family->id, 'stylist_price' => 300]);
        $this->gifts = [
            'duster' => $this->product(['stylist_price' => 500]),
            'detangler' => $this->product(['stylist_price' => 1090]),
            'scissors' => $this->product(['stylist_price' => 1139]),
            'kit' => $this->product(['stylist_price' => 3790]),
        ];
        $ids = array_map(fn (Product $p) => $p->id, $this->gifts);
        $this->deal = Bundle::create([
            'name' => 'Салонска понуда ' . Str::random(4), 'audience' => 'stylist', 'promotion_type' => Bundle::MIX_MATCH, 'is_active' => true,
            'product_family_id' => $family->id,
            'tiers' => [
                ['min' => 20, 'gift_ids' => [$ids['duster']]],
                ['min' => 30, 'gift_ids' => [$ids['detangler']]],
                ['min' => 40, 'gift_ids' => [$ids['scissors']]],
                ['min' => 50, 'gift_ids' => [$ids['kit']]],
                ['min' => 100, 'gift_ids' => array_values($ids)],
            ],
        ]);
        $this->deal->products()->sync(array_fill_keys(array_values($ids), ['quantity' => 1, 'is_bonus' => true, 'bonus_quantity' => 1]));
    }

    private function product(array $attributes): Product
    {
        return Product::factory()->create($attributes + ['price' => 2000, 'quantity' => 500]);
    }

    private function items(int $colours, array $gifts): array
    {
        $items = [['product_id' => $this->shade->id, 'qty' => $colours]];
        foreach ($gifts as $name => $qty) {
            $items[] = ['product_id' => $this->gifts[$name]->id, 'qty' => $qty];
        }

        return $items;
    }

    private function quote(array $items, bool $picked = true): array
    {
        return $this->withToken($this->stylist->createToken('t')->plainTextToken)
            ->postJson('/api/v1/cart/quote', ['items' => $items, 'bundle_ids' => $picked ? [$this->deal->id] : []])
            ->assertOk()->json('data');
    }

    /** product id => [giftQty, lineTotal] */
    private function giftLines(array $quote): array
    {
        return collect($quote['lines'])->mapWithKeys(fn ($line) => [$line['productId'] => [$line['giftQty'], $line['lineTotal']]])->all();
    }

    public static function levels(): array
    {
        return [
            '20 colours: brush' => [20, ['duster']],
            '30 colours: detangler' => [30, ['detangler']],
            '40 colours: scissors' => [40, ['scissors']],
            '50 colours: Fiber Fix kit' => [50, ['kit']],
            '100 colours: all four' => [100, ['duster', 'detangler', 'scissors', 'kit']],
        ];
    }

    #[Test]
    #[DataProvider('levels')]
    public function each_level_gives_its_gifts_for_0_and_charges_the_others(int $colours, array $earned)
    {
        $all = ['duster' => 1, 'detangler' => 1, 'scissors' => 1, 'kit' => 1];
        $quote = $this->quote($this->items($colours, $all));
        $lines = $this->giftLines($quote);

        $charged = 0;
        foreach ($this->gifts as $name => $gift) {
            $price = (float) $gift->stylist_price;
            if (in_array($name, $earned, true)) {
                $this->assertSame([1, 0], [$lines[$gift->id][0], (int) $lines[$gift->id][1]], "$name should be free at $colours");
            } else {
                $this->assertSame(0, $lines[$gift->id][0], "$name should not be free at $colours");
                $this->assertEquals($price, $lines[$gift->id][1]);
                $charged += $price;
            }
        }

        $giftValue = collect($earned)->sum(fn ($name) => (float) $this->gifts[$name]->stylist_price);
        $this->assertEquals($giftValue, $quote['giftDiscount']);
        // The cap and profit floor never charge for a gift: total = colours + gifts not earned + shipping.
        $this->assertEquals(300 * $colours + $charged + $quote['shipping'], $quote['total']);
    }

    #[Test]
    public function dropping_below_a_level_charges_its_gift_again()
    {
        $at50 = $this->quote($this->items(50, ['kit' => 1]));
        $this->assertSame(1, $this->giftLines($at50)[$this->gifts['kit']->id][0]);

        $at49 = $this->quote($this->items(49, ['kit' => 1]));
        $this->assertSame([0, 3790.0], [$this->giftLines($at49)[$this->gifts['kit']->id][0], (float) $this->giftLines($at49)[$this->gifts['kit']->id][1]]);
        $this->assertEquals(0, $at49['giftDiscount']);
        $this->assertEquals(49 * 300 + 3790 + $at49['shipping'], $at49['total']);

        // Below the first level: nothing is free.
        $at19 = $this->quote($this->items(19, ['duster' => 1]));
        $this->assertEquals(0, $at19['bundleDiscount']);
        $this->assertEquals(19 * 300 + 500 + $at19['shipping'], $at19['total']);
    }

    #[Test]
    public function only_one_of_each_gift_is_free()
    {
        $quote = $this->quote($this->items(40, ['scissors' => 3]));
        [$giftQty, $lineTotal] = $this->giftLines($quote)[$this->gifts['scissors']->id];
        $this->assertSame(1, $giftQty);
        $this->assertEquals(2 * 1139, $lineTotal);
        $this->assertEquals(1139, $quote['giftDiscount']);
    }

    #[Test]
    public function gifts_are_never_free_when_the_offer_is_not_picked()
    {
        $quote = $this->quote($this->items(100, ['duster' => 1, 'detangler' => 1, 'scissors' => 1, 'kit' => 1]), false);
        $this->assertEquals(0, $quote['bundleDiscount']);
        $this->assertEquals(0, $quote['giftDiscount']);
        $this->assertTrue(collect($quote['lines'])->every(fn ($line) => $line['giftQty'] === 0));
    }

    #[Test]
    public function a_gift_without_a_price_can_be_given_but_not_sold()
    {
        $this->gifts['duster']->update(['price' => 0, 'stylist_price' => 0]);

        $this->assertEquals(20 * 300, $this->quote($this->items(20, ['duster' => 1]))['subtotal']);

        // Not earned: the cart is still priced (so it can drop the gift), but it cannot be ordered.
        $this->quote($this->items(19, ['duster' => 1]));
        $this->withToken($this->stylist->createToken('t')->plainTextToken)->postJson('/api/v1/orders', [
            'items' => $this->items(19, ['duster' => 1]),
            'bundle_ids' => [$this->deal->id],
            'shipping_address' => [
                'firstName' => 'Ana', 'lastName' => 'Test', 'email' => 'ana@example.com', 'phone' => '070111222',
                'address' => '1 Street', 'city' => 'Skopje', 'state' => 'MK', 'zip' => '1000',
            ],
            'payment_method' => 'cod',
        ])->assertStatus(422);
    }

    #[Test]
    public function gifts_stay_free_next_to_a_colour_deal_on_the_same_colours()
    {
        // "бои по избор": 30 colours = 3 free, picked after the salon offer.
        $colours = Bundle::create([
            'name' => 'Бои по избор ' . Str::random(4), 'audience' => 'stylist', 'promotion_type' => Bundle::MIX_MATCH, 'is_active' => true,
            'product_family_id' => $this->shade->product_family_id,
            'tiers' => [['min' => 30, 'free' => 3]],
        ]);
        $quote = $this->withToken($this->stylist->createToken('t')->plainTextToken)
            ->postJson('/api/v1/cart/quote', [
                'items' => $this->items(100, ['duster' => 1, 'detangler' => 1, 'scissors' => 1, 'kit' => 1]),
                'bundle_ids' => [$this->deal->id, $colours->id],
            ])->assertOk()->json('data');

        $this->assertEqualsCanonicalizing([(string) $this->deal->id, (string) $colours->id], $quote['appliedBundleIds']);
        $this->assertSame([], $quote['replacedBundles']);
        foreach ($this->gifts as $name => $gift) {
            $this->assertSame([1, 0], [$this->giftLines($quote)[$gift->id][0], (int) $this->giftLines($quote)[$gift->id][1]], "$name free");
        }
        // The colour deal still takes 3 colours off.
        $this->assertEquals(3 * 300, $quote['bundleDiscount']);
    }

    #[Test]
    public function the_saved_order_has_the_gifts_at_0_and_the_cart_total()
    {
        $items = $this->items(100, ['duster' => 1, 'detangler' => 1, 'scissors' => 2, 'kit' => 1]);
        $cart = $this->quote($items);

        $id = $this->withToken($this->stylist->createToken('o')->plainTextToken)->postJson('/api/v1/orders', [
            'items' => $items,
            'bundle_ids' => [$this->deal->id],
            'shipping_address' => [
                'firstName' => 'Ana', 'lastName' => 'Test', 'email' => 'ana@example.com', 'phone' => '070111222',
                'address' => '1 Street', 'city' => 'Skopje', 'state' => 'MK', 'zip' => '1000',
            ],
            'payment_method' => 'cod',
        ])->assertStatus(201)->json('data.id');

        $order = Order::with('items')->findOrFail($id);
        $this->assertEquals($cart['total'], (float) $order->total);
        foreach ($this->gifts as $gift) {
            $free = $order->items->where('product_id', $gift->id)->where('price', 0);
            $this->assertSame(1, (int) $free->sum('quantity'), "{$gift->id} gift line at 0");
        }
        // The second pair of scissors is paid.
        $this->assertSame(1, (int) $order->items->where('product_id', $this->gifts['scissors']->id)->where('price', '>', 0)->sum('quantity'));
        // Lines minus discount plus shipping = total, as the email and invoice add it up.
        $lines = $order->items->sum(fn ($item) => (float) $item->price * $item->quantity);
        $this->assertEquals((float) $order->total, $lines - (float) $order->discount + (float) $order->shipping);
        // Stock: one gift is taken off the shelf like any sold unit.
        $this->assertEquals(499, $this->gifts['kit']->fresh()->quantity);
    }
}
