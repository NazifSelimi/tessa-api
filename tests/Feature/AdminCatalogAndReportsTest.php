<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\DistributorCode;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\FeatureService;
use App\Support\AccessTokens;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Brands, categories, distributor codes, AI keys and the sales/product reports. */
class AdminCatalogAndReportsTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function asAdmin()
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->admin->createToken('t')->plainTextToken);
    }

    // ---------------------------------------------------------------- brands

    #[Test]
    public function brands_are_created_renamed_and_kept_unique(): void
    {
        $id = $this->asAdmin()->postJson('/api/v1/admin/brands', ['name' => 'Zz Test Brand'])->assertCreated()->json('data.id');
        $this->asAdmin()->postJson('/api/v1/admin/brands', ['name' => 'Zz Test Brand'])->assertStatus(422);
        $this->asAdmin()->postJson('/api/v1/admin/brands', [])->assertStatus(422);

        $this->asAdmin()->putJson("/api/v1/admin/brands/{$id}", ['name' => 'Zz Test Brand'])->assertOk(); // same name on itself
        $this->asAdmin()->putJson("/api/v1/admin/brands/{$id}", ['name' => 'Zz Renamed Brand'])->assertOk()->assertJsonPath('data.name', 'Zz Renamed Brand');
        $this->asAdmin()->putJson('/api/v1/admin/brands/999999999', ['name' => 'Ghost'])->assertNotFound();
    }

    #[Test]
    public function a_brand_with_products_cannot_be_deleted_but_an_empty_one_can(): void
    {
        $busy = Brand::factory()->create();
        Product::factory()->create(['brand_id' => $busy->id]);
        $empty = Brand::factory()->create();

        $this->asAdmin()->deleteJson("/api/v1/admin/brands/{$busy->id}")->assertStatus(400);
        $this->asAdmin()->deleteJson("/api/v1/admin/brands/{$empty->id}")->assertOk();

        $this->assertDatabaseHas('brands', ['id' => $busy->id]);
        $this->assertDatabaseMissing('brands', ['id' => $empty->id]);
    }

    // ------------------------------------------------------------- categories

    #[Test]
    public function categories_are_created_unique_and_protected_while_in_use(): void
    {
        $this->asAdmin()->postJson('/api/v1/admin/categories', ['name' => 'Zz Test Category'])->assertCreated();
        $this->asAdmin()->postJson('/api/v1/admin/categories', ['name' => 'Zz Test Category'])->assertStatus(422);

        $busy = Category::factory()->create();
        Product::factory()->create(['category_id' => $busy->id]);
        $empty = Category::factory()->create();

        $this->asAdmin()->deleteJson("/api/v1/admin/categories/{$busy->id}")->assertStatus(400);
        $this->asAdmin()->deleteJson("/api/v1/admin/categories/{$empty->id}")->assertOk();
        $this->assertDatabaseHas('categories', ['id' => $busy->id]);
    }

    // ------------------------------------------------------- distributor codes

    #[Test]
    public function distributor_codes_list_searches_filters_and_counts(): void
    {
        app(FeatureService::class)->update(['distributors' => true]);
        $maker = User::factory()->create(['role' => User::ROLE_STYLIST, 'first_name' => 'Zzcodemaker']);
        DistributorCode::factory()->create(['code' => 'ZZ-FREE-1', 'created_by' => $maker->id]);
        DistributorCode::factory()->create(['code' => 'ZZ-USED-1', 'used' => true]);
        DistributorCode::factory()->create(['code' => 'ZZ-OLD-1', 'expires_at' => now()->subDay()]);

        $codes = fn (string $q) => array_column($this->asAdmin()->getJson('/api/v1/admin/distributor-codes?per_page=100&' . $q)->assertOk()->json('data.data'), 'code');

        $this->assertSame(['ZZ-FREE-1'], $codes('search=Zzcodemaker'));
        $this->assertContains('ZZ-USED-1', $codes('used=true'));
        $this->assertNotContains('ZZ-USED-1', $codes('used=false'));

        $stats = $this->asAdmin()->getJson('/api/v1/admin/distributor-codes/stats')->assertOk()->json('data');
        $this->assertGreaterThanOrEqual(3, $stats['totalCodes']);
        $this->assertGreaterThanOrEqual(1, $stats['usedCodes']);
        $this->assertLessThan($stats['totalCodes'], $stats['activeCodes']);

        $perPage = $this->asAdmin()->getJson('/api/v1/admin/distributor-codes?per_page=999999')->json('data.meta.per_page');
        $this->assertLessThanOrEqual(100, (int) $perPage);
    }

    // --------------------------------------------------------------- AI keys

    #[Test]
    public function ai_keys_are_listed_and_revoked_only_by_their_owner(): void
    {
        app(FeatureService::class)->update(['mcp' => true]);
        $this->asAdmin()->postJson('/api/v1/admin/ai-tokens', ['name' => 'Claude'])->assertCreated();

        $list = $this->asAdmin()->getJson('/api/v1/admin/ai-tokens')->assertOk()->json('data');
        $this->assertStringEndsWith('/api/mcp', $list['endpoint']);
        $names = array_column($list['tokens'], 'name');
        $this->assertSame(['Claude'], $names, 'the login token is not listed');
        $id = $list['tokens'][0]['id'];

        $otherAdmin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->app['auth']->forgetGuards();
        $this->withToken($otherAdmin->createToken('t')->plainTextToken)->deleteJson("/api/v1/admin/ai-tokens/{$id}")->assertNotFound();

        $loginTokenId = $this->admin->tokens()->where('name', 'not like', AccessTokens::AI_PREFIX . '%')->value('id');
        $this->asAdmin()->deleteJson("/api/v1/admin/ai-tokens/{$loginTokenId}")->assertNotFound();

        $this->asAdmin()->deleteJson("/api/v1/admin/ai-tokens/{$id}")->assertOk();
        $this->assertSame([], $this->asAdmin()->getJson('/api/v1/admin/ai-tokens')->json('data.tokens'));
    }

    // ---------------------------------------------------------------- reports

    private function order(float $total, int $status, string $createdAt): Order
    {
        $order = Order::factory()->create(['total' => $total, 'status' => $status]);
        $order->forceFill(['created_at' => $createdAt])->save();

        return $order;
    }

    #[Test]
    public function the_sales_report_includes_the_whole_end_day_and_skips_cancelled_orders(): void
    {
        $day = '2031-03-10';
        $this->order(1000, Order::STATUS_PAID, "$day 09:00:00");
        $this->order(500, Order::STATUS_SHIPPED, "$day 22:30:00");
        $this->order(9999, Order::STATUS_CANCELLED, "$day 12:00:00");
        $this->order(700, Order::STATUS_PAID, '2031-03-11 00:00:01');

        $data = $this->asAdmin()->getJson("/api/v1/admin/reports/sales?start_date=$day&end_date=$day")->assertOk()->json('data');

        $this->assertEquals(1500, $data['totalSales']);
        $this->assertEquals(2, $data['totalOrders']);
        $this->assertEquals(750, $data['averageOrderValue']);
        $this->assertSame([['date' => $day, 'sales' => 1500, 'orders' => 2]], $data['chartData']);
    }

    #[Test]
    public function the_sales_report_groups_by_week_and_month_and_checks_dates(): void
    {
        $this->order(100, Order::STATUS_PAID, '2031-05-01 10:00:00');
        $this->order(200, Order::STATUS_PAID, '2031-05-20 10:00:00');

        $month = $this->asAdmin()->getJson('/api/v1/admin/reports/sales?start_date=2031-05-01&end_date=2031-05-31&group_by=month')->json('data.chartData');
        $this->assertSame([['date' => '2031-05', 'sales' => 300, 'orders' => 2]], $month);

        $weeks = $this->asAdmin()->getJson('/api/v1/admin/reports/sales?start_date=2031-05-01&end_date=2031-05-31&group_by=week')->json('data.chartData');
        $this->assertCount(2, $weeks);

        $this->asAdmin()->getJson('/api/v1/admin/reports/sales?start_date=2031-05-31&end_date=2031-05-01')->assertStatus(422);
        $this->asAdmin()->getJson('/api/v1/admin/reports/sales?start_date=2031-05-01&end_date=2031-05-31&group_by=hour')->assertStatus(422);
        $this->asAdmin()->getJson('/api/v1/admin/reports/sales')->assertStatus(422);
    }

    #[Test]
    public function the_product_report_lists_top_sellers_low_and_out_of_stock(): void
    {
        $out = Product::factory()->create(['name' => 'Zz Out Of Stock', 'quantity' => 0]);
        $low = Product::factory()->create(['name' => 'Zz Low Stock', 'quantity' => 2]);
        $hit = Product::factory()->create(['name' => 'Zz Best Seller', 'quantity' => 50, 'price' => 100]);
        \App\Models\Item::query()->insert([
            'order_id' => Order::factory()->create()->id, 'product_id' => $hit->id,
            'quantity' => 100000, 'price' => 100, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $data = $this->asAdmin()->getJson('/api/v1/admin/reports/products')->assertOk()->json('data');

        $top = $data['topSelling'][0];
        $this->assertSame('Zz Best Seller', $top['name']);
        $this->assertEquals(100000, $top['totalSold']);
        $this->assertNotEmpty($top['image']);
        $this->assertContains($out->name, array_column($data['outOfStock'], 'name'));
        $this->assertContains($low->name, array_column($data['lowStock'], 'name'));
    }

    #[Test]
    public function overview_summary_and_slow_movers_answer_for_every_period(): void
    {
        app(FeatureService::class)->update(['sales_reports' => true]);
        $product = Product::factory()->create(['price' => 900, 'quantity' => 20]);
        $customer = User::factory()->create();
        $this->app['auth']->forgetGuards();
        $this->withToken($customer->createToken('t')->plainTextToken)->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'qty' => 2]],
            'shipping_address' => ['firstName' => 'R', 'lastName' => 'P', 'email' => 'r@example.com', 'phone' => '070111222', 'address' => 'S', 'city' => 'Skopje', 'zip' => '1000'],
        ])->assertCreated();

        foreach (['this_week', 'this_month', 'last_month', 'this_year'] as $period) {
            $this->asAdmin()->getJson("/api/v1/admin/reports/overview?period=$period")->assertOk()
                ->assertJsonStructure(['data' => ['period', 'summary', 'previous', 'changes', 'timeline', 'byStatus', 'byBrand', 'topProducts', 'topCustomers']]);
            $this->asAdmin()->getJson("/api/v1/admin/reports/summary?period=$period")->assertOk()->assertJsonStructure(['data' => ['summary', 'changes']]);
        }

        $today = now()->toDateString();
        $overview = $this->asAdmin()->getJson("/api/v1/admin/reports/overview?period=custom&from=$today&to=$today&group_by=day")->assertOk()->json('data');
        $this->assertContains($product->name, array_column($overview['topProducts'], 'name'));

        $this->asAdmin()->getJson('/api/v1/admin/reports/overview?period=custom')->assertStatus(422);
        $this->asAdmin()->getJson('/api/v1/admin/reports/overview?period=forever')->assertStatus(422);
        $this->asAdmin()->getJson("/api/v1/admin/reports/overview?period=custom&from=$today&to=2000-01-01")->assertStatus(422);

        $this->asAdmin()->getJson('/api/v1/admin/reports/slow-movers?days=30')->assertOk();
        $this->asAdmin()->getJson('/api/v1/admin/reports/slow-movers')->assertOk();
        $this->asAdmin()->getJson('/api/v1/admin/reports/slow-movers?days=3')->assertStatus(422);
        $this->asAdmin()->getJson('/api/v1/admin/reports/slow-movers?days=5000')->assertStatus(422);
    }
}
