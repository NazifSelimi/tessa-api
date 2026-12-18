<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ActivityLogTest extends TestCase
{
    use DatabaseTransactions;

    private const VISITOR = 'visitor-test-1234';

    private function product(): Product
    {
        return Product::factory()->create([
            'brand_id' => Brand::factory()->create()->id,
            'category_id' => Category::factory()->create()->id,
            'price' => 1000,
            'stylist_price' => 900,
            'quantity' => 5,
        ]);
    }

    #[Test]
    public function sign_in_and_failed_sign_in_are_recorded_without_the_password(): void
    {
        $user = User::factory()->create(['email' => 'activity@example.com', 'password' => Hash::make('secret-pass-1')]);

        $this->withHeader('X-Visitor-Id', self::VISITOR)
            ->postJson('/api/v1/auth/login', ['identifier' => 'activity@example.com', 'password' => 'wrong-pass-1'])
            ->assertStatus(422);
        $this->withHeader('X-Visitor-Id', self::VISITOR)
            ->postJson('/api/v1/auth/login', ['identifier' => 'activity@example.com', 'password' => 'secret-pass-1'])
            ->assertOk();

        $failed = ActivityLog::where('action', 'login_failed')->latest('id')->first();
        $this->assertNotNull($failed);
        $this->assertSame('activity@example.com', $failed->meta['login']);
        $this->assertStringNotContainsString('wrong-pass', json_encode($failed->meta));

        $this->assertDatabaseHas('activity_logs', ['action' => 'login', 'user_id' => $user->id, 'visitor_id' => self::VISITOR]);
    }

    #[Test]
    public function guest_product_views_cart_and_order_are_recorded_and_reloads_are_not_repeated(): void
    {
        $product = $this->product();
        $guest = fn () => $this->withHeader('X-Visitor-Id', self::VISITOR);

        $guest()->getJson("/api/v1/products/{$product->id}")->assertOk();
        $guest()->getJson("/api/v1/products/{$product->id}")->assertOk();
        $this->assertSame(1, ActivityLog::where('action', 'product_viewed')->where('visitor_id', self::VISITOR)->count());
        $this->assertDatabaseHas('activity_logs', ['action' => 'product_viewed', 'subject_type' => 'product', 'subject_id' => $product->id]);

        $quote = ['items' => [['product_id' => $product->id, 'qty' => 2]]];
        $guest()->postJson('/api/v1/cart/quote', $quote)->assertOk();
        $guest()->postJson('/api/v1/cart/quote', $quote)->assertOk();
        $this->assertSame(1, ActivityLog::where('action', 'cart_viewed')->where('visitor_id', self::VISITOR)->count());
        $this->assertSame([[$product->id, 2]], ActivityLog::where('action', 'cart_viewed')->first()->meta['items']);

        $order = $guest()->postJson('/api/v1/checkout', [
            'items' => [['product_id' => $product->id, 'qty' => 2]],
            'shipping_address' => [
                'firstName' => 'Guest', 'lastName' => 'Customer', 'email' => 'guest@example.com',
                'phone' => '070123123', 'address' => 'Street 1', 'city' => 'Skopje', 'zip' => '1000',
            ],
            'payment_method' => 'cod',
        ])->assertCreated();

        $log = ActivityLog::where('action', 'order_placed')->latest('id')->first();
        $this->assertSame('order', $log->subject_type);
        $this->assertSame((int) $order->json('data.id'), (int) $log->subject_id);
        $this->assertNull($log->user_id);
    }

    #[Test]
    public function admin_changes_are_recorded_and_admin_reads_are_not(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_stylist' => false]);
        $customer = User::factory()->create(['role' => User::ROLE_USER, 'is_stylist' => false]);
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/admin/users')->assertOk();
        $this->putJson("/api/v1/admin/users/{$customer->id}", ['first_name' => 'Renamed'])->assertSuccessful();

        $this->assertSame(0, ActivityLog::where('user_id', $admin->id)->where('action', '!=', 'admin_change')->count());
        $log = ActivityLog::where('user_id', $admin->id)->where('action', 'admin_change')->first();
        $this->assertNotNull($log);
        $this->assertSame('PUT', $log->meta['method']);
        $this->assertSame('users/{id}', $log->meta['route']);
        $this->assertEquals($customer->id, $log->meta['ids']['id']);
    }

    #[Test]
    public function admin_list_shows_a_persons_guest_steps_with_their_account(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_stylist' => false]);
        $user = User::factory()->create(['role' => User::ROLE_USER, 'is_stylist' => false, 'first_name' => 'Ana']);
        $product = $this->product();

        ActivityLog::create(['visitor_id' => self::VISITOR, 'action' => 'product_viewed', 'subject_type' => 'product', 'subject_id' => $product->id]);
        ActivityLog::create(['user_id' => $user->id, 'visitor_id' => self::VISITOR, 'action' => 'login']);
        ActivityLog::create(['visitor_id' => 'someone-else-999', 'action' => 'product_viewed']);

        Sanctum::actingAs($admin);
        $response = $this->getJson("/api/v1/admin/activity?user_id={$user->id}")->assertOk();

        $this->assertSame(2, $response->json('meta.total'));
        $this->assertSame('login', $response->json('data.0.action'));
        $this->assertSame('Ana', explode(' ', $response->json('data.0.user.name'))[0]);
        $this->assertSame($product->name, $response->json('data.1.subject.label'));
        $this->assertEquals(1, $response->json('meta.actions.product_viewed'));

        $this->getJson('/api/v1/admin/activity?action=login')->assertOk();
    }

    #[Test]
    public function customers_cannot_read_the_activity_log(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_USER, 'is_stylist' => false]));

        $this->getJson('/api/v1/admin/activity')->assertForbidden();
    }
}
