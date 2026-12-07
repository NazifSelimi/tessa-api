<?php

namespace Tests\Feature;

use App\Events\OrderStatusUpdated;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\FeatureService;
use App\Services\ReferralService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Coupons, admin order filters and statuses, stylist referral codes and store credit. */
class MoneyAdminEdgeCasesTest extends TestCase
{
    use DatabaseTransactions;

    private function as(User $user)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('t')->plainTextToken);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function coupon(array $attrs = []): Coupon
    {
        return Coupon::factory()->create($attrs + [
            'type' => 'percentage', 'value' => 10, 'quantity' => 5,
            'expiration_date' => now()->addDays(10), 'min_purchase' => null, 'max_discount' => null,
        ]);
    }

    // ------------------------------------------------------------ coupon check

    #[Test]
    public function the_coupon_check_says_not_found_expired_used_up_or_ok(): void
    {
        $this->coupon(['code' => 'GOOD-10']);
        $this->coupon(['code' => 'OLD-10', 'expiration_date' => now()->subDays(2)]);
        $this->coupon(['code' => 'GONE-10', 'quantity' => 0]);

        $this->postJson('/api/v1/coupons/validate', ['code' => 'NOPE', 'subtotal' => 1000])->assertNotFound();
        $this->postJson('/api/v1/coupons/validate', ['code' => 'OLD-10', 'subtotal' => 1000])->assertStatus(422);
        $this->postJson('/api/v1/coupons/validate', ['code' => 'GONE-10', 'subtotal' => 1000])->assertStatus(422);
        $this->postJson('/api/v1/coupons/validate', ['code' => 'GOOD-10', 'subtotal' => 1000])
            ->assertOk()->assertJsonPath('data.valid', true);
    }

    #[Test]
    public function the_coupon_check_needs_a_code_and_a_sane_subtotal(): void
    {
        $this->postJson('/api/v1/coupons/validate', [])->assertStatus(422)->assertJsonValidationErrors(['code', 'subtotal']);
        $this->postJson('/api/v1/coupons/validate', ['code' => 'X', 'subtotal' => -5])->assertStatus(422);
        $this->postJson('/api/v1/coupons/validate', ['code' => str_repeat('A', 51), 'subtotal' => 5])->assertStatus(422);
    }

    #[Test]
    public function guessing_coupon_codes_is_rate_limited(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->postJson('/api/v1/coupons/validate', ['code' => 'GUESS' . $i, 'subtotal' => 100]);
        }

        $this->postJson('/api/v1/coupons/validate', ['code' => 'GUESS21', 'subtotal' => 100])->assertStatus(429);
    }

    #[Test]
    public function a_fixed_coupon_never_discounts_more_than_the_order(): void
    {
        $coupon = $this->coupon(['type' => 'fixed', 'value' => 5000]);

        $this->assertEquals(300.0, $coupon->calculateDiscount(300));
        $this->assertEquals(15.0, $this->coupon(['type' => 'percentage', 'value' => 10])->calculateDiscount(150));
    }

    // ------------------------------------------------------------ admin coupons

    #[Test]
    public function the_admin_coupon_list_searches_and_filters_by_status(): void
    {
        $this->coupon(['code' => 'ACTIVE-ONE']);
        $this->coupon(['code' => 'EXPIRED-ONE', 'expiration_date' => now()->subDays(3)]);
        $this->coupon(['code' => 'EMPTY-ONE', 'quantity' => 0]);
        $admin = $this->admin();

        $codes = fn (string $q) => array_column($this->as($admin)->getJson('/api/v1/admin/coupons?per_page=100&' . $q)->assertOk()->json('data'), 'code');

        $this->assertSame(['ACTIVE-ONE'], $codes('search=ACTIVE-ONE'));
        $this->assertContains('ACTIVE-ONE', $codes('status=active'));
        $this->assertNotContains('EXPIRED-ONE', $codes('status=active'));
        $this->assertNotContains('EMPTY-ONE', $codes('status=active'));
        $this->assertContains('EXPIRED-ONE', $codes('status=expired'));
        $this->assertContains('EMPTY-ONE', $codes('status=expired'));
        $this->assertNotContains('ACTIVE-ONE', $codes('status=expired'));
    }

    #[Test]
    public function the_admin_opens_one_coupon_or_gets_not_found(): void
    {
        $coupon = $this->coupon(['code' => 'SHOW-ME']);
        $admin = $this->admin();

        $this->as($admin)->getJson('/api/v1/admin/coupons/' . $coupon->id)->assertOk()->assertJsonPath('data.code', 'SHOW-ME');
        $this->as($admin)->getJson('/api/v1/admin/coupons/999999999')->assertNotFound();
    }

    #[Test]
    public function coupon_codes_must_be_capitals_and_unique_and_percentages_at_most_100(): void
    {
        $this->coupon(['code' => 'TAKEN']);
        $admin = $this->admin();
        $base = ['type' => 'percentage', 'value' => 10, 'quantity' => 1, 'expiration_date' => now()->addDay()->toDateString()];

        $this->as($admin)->postJson('/api/v1/admin/coupons', ['code' => 'lower'] + $base)->assertStatus(422);
        $this->as($admin)->postJson('/api/v1/admin/coupons', ['code' => 'TAKEN'] + $base)->assertStatus(422);
        $this->as($admin)->postJson('/api/v1/admin/coupons', ['code' => 'BIG', 'value' => 150] + $base)->assertStatus(422);
        $this->as($admin)->postJson('/api/v1/admin/coupons', ['code' => 'ZERO', 'value' => 0] + $base)->assertStatus(422);
        $this->as($admin)->postJson('/api/v1/admin/coupons', ['code' => 'PAST', 'expiration_date' => now()->subDays(2)->toDateString()] + $base)->assertStatus(422);
    }

    #[Test]
    public function the_old_expiration_date_name_still_saves(): void
    {
        $coupon = $this->coupon(['code' => 'RENAME-DATE']);
        $date = now()->addDays(40)->toDateString();

        $this->as($this->admin())->putJson('/api/v1/admin/coupons/' . $coupon->id, ['expirationDate' => $date])->assertOk();

        $this->assertSame($date, $coupon->fresh()->expiration_date->toDateString());
    }

    // ------------------------------------------------------------ admin orders

    private function placeOrder(User $customer, array $address = []): Order
    {
        $product = Product::factory()->create(['price' => 500, 'quantity' => 20]);
        $this->as($customer)->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'qty' => 1]],
            'shipping_address' => $address + [
                'firstName' => $customer->first_name, 'lastName' => $customer->last_name, 'email' => $customer->email,
                'phone' => '+38970444555', 'address' => 'S 1', 'city' => 'Skopje', 'zip' => '1000',
            ],
        ])->assertCreated();

        return Order::latest('id')->firstOrFail();
    }

    #[Test]
    public function the_admin_order_list_filters_by_status_date_and_search(): void
    {
        $marta = User::factory()->create(['first_name' => 'Marta', 'last_name' => 'Unique', 'email' => 'marta-unique@example.com']);
        $order = $this->placeOrder($marta, ['phone' => '+38970987654']);
        $other = $this->placeOrder(User::factory()->create());
        $other->update(['status' => Order::STATUS_SHIPPED]);
        $admin = $this->admin();

        $ids = fn (string $q) => array_map('strval', array_column($this->as($admin)->getJson('/api/v1/admin/orders?per_page=100&' . $q)->assertOk()->json('data'), 'id'));

        foreach (['Marta', 'Unique', 'marta-unique@', '987654', (string) $order->id] as $term) {
            $this->assertContains((string) $order->id, $ids('search=' . urlencode($term)), $term);
            $this->assertNotContains((string) $other->id, $ids('search=' . urlencode($term)), $term);
        }

        $this->assertContains((string) $other->id, $ids('status=shipped'));
        $this->assertNotContains((string) $order->id, $ids('status=shipped'));
        $this->assertNotEmpty($ids('status=made-up'), 'an unknown status filter is ignored');

        $today = now()->toDateString();
        $this->assertContains((string) $order->id, $ids("date_from=$today&date_to=$today"));
        $this->assertNotContains((string) $order->id, $ids('date_to=' . now()->subYear()->toDateString()));
        $this->assertNotContains((string) $order->id, $ids('date_from=' . now()->addDay()->toDateString()));
    }

    #[Test]
    public function an_unknown_order_status_is_refused(): void
    {
        $order = $this->placeOrder(User::factory()->create());

        $this->as($this->admin())->putJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'teleported'])->assertStatus(422);
        $this->as($this->admin())->putJson('/api/v1/admin/orders/999999999/status', ['status' => 'shipped'])->assertNotFound();

        $this->assertSame(Order::STATUS_PENDING, $order->fresh()->status);
    }

    #[Test]
    public function the_service_refuses_an_unknown_status_directly(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        app(\App\Services\AdminOrderService::class)->updateStatus(1, 'teleported');
    }

    #[Test]
    public function a_failing_notification_does_not_undo_the_status_change(): void
    {
        $order = $this->placeOrder(User::factory()->create());
        Event::listen(OrderStatusUpdated::class, fn () => throw new \RuntimeException('mail server down'));

        $this->as($this->admin())->putJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'confirmed'])->assertOk();

        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
    }

    // ------------------------------------------------------- referral codes

    private function referralsOn(): void
    {
        app(FeatureService::class)->update(['referrals' => true]);
        Setting::put('referral.discount_percentage', 10);
        Setting::put('referral.commission_percentage', 5);
    }

    #[Test]
    public function the_admin_gives_a_stylist_a_code_but_never_a_customer(): void
    {
        $this->referralsOn();
        $stylist = User::factory()->create(['role' => User::ROLE_STYLIST]);
        $customer = User::factory()->create();
        $admin = $this->admin();

        $this->as($admin)->postJson('/api/v1/admin/referrals', ['stylistId' => $stylist->id])->assertCreated();
        $this->as($admin)->postJson('/api/v1/admin/referrals', ['stylistId' => $customer->id])->assertStatus(422);
        $this->as($admin)->postJson('/api/v1/admin/referrals', ['stylistId' => 999999999])->assertStatus(422);
    }

    #[Test]
    public function the_admin_edits_a_code_within_limits(): void
    {
        $this->referralsOn();
        $stylist = User::factory()->create(['role' => User::ROLE_STYLIST]);
        $coupon = app(ReferralService::class)->codeFor($stylist);
        $admin = $this->admin();

        $this->as($admin)->putJson('/api/v1/admin/referrals/' . $coupon->id, [
            'code' => 'ana-salon', 'discountPercentage' => 15, 'commissionPercentage' => 7.5,
            'firstOrderOnly' => false, 'isActive' => false,
        ])->assertOk();

        $fresh = Coupon::where('stylist_id', $stylist->id)->firstOrFail();
        $this->assertSame('ANA-SALON', $fresh->code);
        $this->assertEquals(15, $fresh->value);
        $this->assertEquals(7.5, $fresh->commission_percentage);
        $this->assertFalse((bool) $fresh->first_order_only);
        $this->assertFalse((bool) $fresh->is_active);
        $this->assertFalse($fresh->isValid(), 'a switched-off code no longer works');

        $this->as($admin)->putJson('/api/v1/admin/referrals/' . $fresh->id, ['discountPercentage' => 51])->assertStatus(422);
        $this->as($admin)->putJson('/api/v1/admin/referrals/' . $fresh->id, ['commissionPercentage' => 31])->assertStatus(422);
    }

    #[Test]
    public function a_normal_coupon_cannot_be_edited_as_a_referral_code(): void
    {
        $this->referralsOn();
        $coupon = $this->coupon(['code' => 'NOT-REFERRAL']);

        $this->as($this->admin())->putJson('/api/v1/admin/referrals/' . $coupon->id, ['discountPercentage' => 40])->assertNotFound();
        $this->assertEquals(10, $coupon->fresh()->value);
    }

    #[Test]
    public function the_admin_adds_and_removes_store_credit_with_a_note(): void
    {
        $this->referralsOn();
        $customer = User::factory()->create();
        $admin = $this->admin();

        $this->as($admin)->postJson("/api/v1/admin/users/{$customer->id}/store-credit", ['amount' => 300, 'note' => 'Gift'])
            ->assertCreated()->assertJsonPath('data.balance', 300);
        $this->as($admin)->postJson("/api/v1/admin/users/{$customer->id}/store-credit", ['amount' => -100, 'note' => 'Fix'])
            ->assertCreated()->assertJsonPath('data.balance', 200);
        // A payout larger than the balance is refused; taking exactly all of it is fine.
        $this->as($admin)->postJson("/api/v1/admin/users/{$customer->id}/store-credit", ['amount' => -500, 'note' => 'Typo'])
            ->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->as($admin)->postJson("/api/v1/admin/users/{$customer->id}/store-credit", ['amount' => -200, 'note' => 'Payout'])
            ->assertCreated()->assertJsonPath('data.balance', 0);

        $this->as($admin)->postJson("/api/v1/admin/users/{$customer->id}/store-credit", ['amount' => 0, 'note' => 'x'])->assertStatus(422);
        $this->as($admin)->postJson("/api/v1/admin/users/{$customer->id}/store-credit", ['amount' => 50])->assertStatus(422);
        $this->as($admin)->postJson("/api/v1/admin/users/{$customer->id}/store-credit", ['amount' => 2000000, 'note' => 'x'])->assertStatus(422);
        $this->as($admin)->postJson('/api/v1/admin/users/999999999/store-credit', ['amount' => 5, 'note' => 'x'])->assertNotFound();
    }

    #[Test]
    public function referral_admin_pages_close_when_the_feature_is_off(): void
    {
        app(FeatureService::class)->update(['referrals' => false]);

        $this->as($this->admin())->getJson('/api/v1/admin/referrals')->assertNotFound();
    }
}
