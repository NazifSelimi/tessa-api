<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderInfo;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\AdminQuery\AdminQueryService;
use App\Services\BusinessProfile;
use App\Services\Documents\DocumentShop;
use App\Services\SalesReportService;
use App\Support\Reports\ReportPeriod;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Admin query tool edge cases, PDF shop details/logo, sales report details, product problem list. */
class QueryDocumentsProblemsTest extends TestCase
{
    use DatabaseTransactions;

    private function queryTool(): AdminQueryService
    {
        return app(AdminQueryService::class);
    }

    private function refused(string $entity, ?array $filter, ?array $sort = null): string
    {
        try {
            $this->queryTool()->run($entity, $filter, $sort);
        } catch (ValidationException $e) {
            return implode(' ', array_merge(...array_values($e->errors())));
        }
        $this->fail('Expected the query to be refused');
    }

    private function one(string $field, string $op, mixed $value = null): array
    {
        return ['logic' => 'and', 'conditions' => [['field' => $field, 'op' => $op, 'value' => $value]]];
    }

    // ------------------------------------------------------------ query tool

    #[Test]
    public function bad_filters_are_refused_with_a_plain_reason(): void
    {
        $this->assertStringContainsString('Unknown data type', $this->refused('secrets', null));
        $this->assertStringContainsString('Cannot sort by', $this->refused('products', null, ['field' => 'password']));
        $this->assertStringContainsString('"conditions" list', $this->refused('products', ['logic' => 'and']));
        $this->assertStringContainsString('Logic must be', $this->refused('products', ['logic' => 'xor', 'conditions' => []]));
        $this->assertStringContainsString('must be an object', $this->refused('products', ['logic' => 'and', 'conditions' => ['oops']]));
        $this->assertStringContainsString('Too many conditions', $this->refused('products', ['logic' => 'and', 'conditions' => array_fill(0, 41, ['field' => 'price', 'op' => 'gt', 'value' => 1])]));

        $deep = ['field' => 'price', 'op' => 'gt', 'value' => 1];
        for ($i = 0; $i < 6; $i++) {
            $deep = ['logic' => 'and', 'conditions' => [$deep]];
        }
        $this->assertStringContainsString('nested too deeply', $this->refused('products', $deep));

        $this->assertStringContainsString('can compare two fields', $this->refused('products', $this->one('price', 'between', ['field' => 'cost_price'])));
        $this->assertStringContainsString('two values', $this->refused('products', $this->one('price', 'between', [1])));
        $this->assertStringContainsString('at least one value', $this->refused('orders', $this->one('status', 'in', [])));
        $this->assertStringContainsString('Choose from the list', $this->refused('products', $this->one('brand_id', 'in', ['abc'])));
        $this->assertStringContainsString('YYYY-MM-DD', $this->refused('orders', $this->one('created_at', 'gt', '06/12/2026')));
        $this->assertStringContainsString('Enter a value', $this->refused('products', $this->one('name', 'contains', '')));
    }

    #[Test]
    public function dates_text_and_switches_filter_correctly(): void
    {
        $brand = Brand::factory()->create();
        $old = Product::factory()->create(['brand_id' => $brand->id, 'name' => 'Zzq Old', 'is_active' => false, 'manufacturer_code' => null]);
        $old->forceFill(['created_at' => '2020-01-15 10:00:00'])->save();
        $new = Product::factory()->create(['brand_id' => $brand->id, 'name' => 'Zzq New', 'is_active' => true]);
        $new->forceFill(['manufacturer_code' => 'Q-1'])->save();

        $ids = fn (array $condition) => $this->queryTool()->build('products', ['logic' => 'and', 'conditions' => [
            ['field' => 'brand_id', 'op' => 'in', 'value' => [$brand->id]], $condition,
        ]])->pluck('products.id')->sort()->values()->all();

        $this->assertSame([$old->id], $ids(['field' => 'created_at', 'op' => 'between', 'value' => ['2020-01-01', '2020-01-31']]));
        $this->assertSame([$new->id], $ids(['field' => 'created_at', 'op' => 'gt', 'value' => '2021-01-01']));
        $this->assertSame([], $ids(['field' => 'created_at', 'op' => 'empty']));
        $this->assertCount(2, $ids(['field' => 'created_at', 'op' => 'not_empty']));
        $this->assertSame([$new->id], $ids(['field' => 'is_active', 'op' => 'is_true']));
        $this->assertSame([$old->id], $ids(['field' => 'is_active', 'op' => 'is_false']));
        $this->assertSame([$new->id], $ids(['field' => 'name', 'op' => 'eq', 'value' => 'Zzq New']));
        $this->assertSame([$old->id], $ids(['field' => 'name', 'op' => 'neq', 'value' => 'Zzq New']));
        $this->assertSame([$old->id], $ids(['field' => 'manufacturer_code', 'op' => 'empty']));
        $this->assertSame([$new->id], $ids(['field' => 'manufacturer_code', 'op' => 'not_empty']));
        $this->assertCount(2, $ids(['logic' => 'or', 'conditions' => []]), 'an empty group matches everything');
    }

    #[Test]
    public function an_order_row_names_the_customer_or_falls_back_to_the_email(): void
    {
        $order = Order::factory()->create(['user_id' => null, 'total' => 123]);
        OrderInfo::create(['order_id' => $order->id, 'first_name' => '', 'last_name' => '', 'email' => 'only-email@example.com', 'phone' => '070', 'address' => 'S', 'city' => 'C', 'postal_code' => '1', 'country' => 'MK']);

        $rows = $this->queryTool()->run('orders', $this->one('id', 'eq', $order->id))['rows'];

        $this->assertSame('only-email@example.com', $rows[0]['customer']);
    }

    // -------------------------------------------------------------- documents

    #[Test]
    public function shop_details_fall_back_to_safe_defaults(): void
    {
        $broken = new class extends BusinessProfile {
            public function __construct() {}

            public function all(): array
            {
                throw new \RuntimeException('no database');
            }
        };
        $this->assertNotSame('', (new DocumentShop($broken))->get('name'));

        $profile = $this->createMock(BusinessProfile::class);
        $profile->method('all')->willReturn(['name' => '', 'brand_color' => 'red; background:url(x)', 'phone' => '070 111 222']);
        $shop = new DocumentShop($profile);
        $this->assertMatchesRegularExpression('/^#[0-9a-fA-F]{3,8}$/', $shop->get('brand_color'), 'unsafe colours are replaced');
        $this->assertSame('070 111 222', $shop->get('phone'));
        $this->assertNotSame('', $shop->get('name'));
    }

    private function shopWithLogo(string $url): DocumentShop
    {
        $profile = $this->createMock(BusinessProfile::class);
        $profile->method('all')->willReturn(['logo_url' => $url]);

        return new DocumentShop($profile);
    }

    #[Test]
    public function the_logo_is_embedded_only_when_it_is_a_safe_small_image(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
        Http::fake([
            'logo.example/ok.png' => Http::response($png),
            'logo.example/text.png' => Http::response('<html>not an image</html>'),
            'logo.example/gone.png' => Http::response('', 404),
            'logo.example/huge.png' => Http::response(str_repeat('a', 3_000_001)),
            'logo.example/boom.png' => fn () => throw new \RuntimeException('timeout'),
        ]);

        $this->assertStringStartsWith('data:image/png;base64,', $this->shopWithLogo('https://logo.example/ok.png')->logoDataUri());
        $this->assertNull($this->shopWithLogo('https://logo.example/text.png')->logoDataUri());
        $this->assertNull($this->shopWithLogo('https://logo.example/gone.png')->logoDataUri());
        $this->assertNull($this->shopWithLogo('https://logo.example/huge.png')->logoDataUri());
        $this->assertNull($this->shopWithLogo('https://logo.example/boom.png')->logoDataUri());
        $this->assertNull($this->shopWithLogo('')->logoDataUri());
        $this->assertNull($this->shopWithLogo('ftp://logo.example/x.png')->logoDataUri());

        $shop = $this->shopWithLogo('https://logo.example/ok.png');
        $this->assertSame($shop->logoDataUri(), $shop->logoDataUri(), 'loaded once');
    }

    #[Test]
    public function a_local_logo_path_cannot_escape_the_public_folder(): void
    {
        $file = public_path('zz-test-logo.png');
        file_put_contents($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));

        try {
            $this->assertStringStartsWith('data:image/png', $this->shopWithLogo('/zz-test-logo.png')->logoDataUri());
            $this->assertStringStartsWith('data:image/png', $this->shopWithLogo(rtrim((string) config('app.url'), '/') . '/zz-test-logo.png')->logoDataUri());
            $this->assertNull($this->shopWithLogo('/../.env')->logoDataUri());
            $this->assertNull($this->shopWithLogo('/missing-logo.png')->logoDataUri());
        } finally {
            unlink($file);
        }
    }

    // ------------------------------------------------------------ sales report

    #[Test]
    public function slow_movers_show_days_since_the_last_sale_and_stock_value(): void
    {
        $product = Product::factory()->create(['price' => 1000, 'cost_price' => 400, 'quantity' => 3]);
        $product->forceFill(['created_at' => now()->subDays(200)])->save();
        $order = Order::factory()->create(['status' => Order::STATUS_SHIPPED]);
        $order->forceFill(['created_at' => now()->subDays(90)])->save();
        \App\Models\Item::query()->insert(['order_id' => $order->id, 'product_id' => $product->id, 'quantity' => 2, 'price' => 1000, 'created_at' => now(), 'updated_at' => now()]);

        $row = collect(app(SalesReportService::class)->slowMovers(60)['products'] ?? app(SalesReportService::class)->slowMovers(60))
            ->firstWhere('productId', $product->id);

        $this->assertNotNull($row);
        $this->assertSame(90, $row['daysSinceSale']);
        $this->assertSame(2, $row['soldEver']);
        $this->assertEquals(3000, $row['stockValueRetail']);
        $this->assertEquals(1200, $row['stockValueCost']);
    }

    #[Test]
    public function the_overview_names_the_stylist_behind_a_referral_code(): void
    {
        $stylist = User::factory()->create(['role' => User::ROLE_STYLIST, 'first_name' => 'Zzcode', 'last_name' => 'Owner']);
        $coupon = app(\App\Services\ReferralService::class)->codeFor($stylist);
        Order::factory()->create(['coupon_code' => strtolower($coupon->code), 'coupon_id' => $coupon->id, 'total' => 900, 'status' => Order::STATUS_PAID]);
        Coupon::factory()->create(['code' => 'ZZPLAIN', 'stylist_id' => null]);
        Order::factory()->create(['coupon_code' => 'ZZPLAIN', 'total' => 500, 'status' => Order::STATUS_PAID]);

        $codes = collect(app(SalesReportService::class)->overview(ReportPeriod::resolve('this_month'))['codes'])->keyBy(fn ($c) => strtoupper($c['code']));

        $this->assertTrue($codes[$coupon->code]['isReferral']);
        $this->assertSame('Zzcode Owner', $codes[$coupon->code]['stylistName']);
        $this->assertFalse($codes['ZZPLAIN']['isReferral']);
    }

    // -------------------------------------------------------- product problems

    #[Test]
    public function the_problem_list_finds_every_kind_of_problem(): void
    {
        $other = Brand::factory()->create(['name' => 'Other']);
        $otherCategory = Category::factory()->create(['name' => 'Other']);
        $p = Product::factory()->create([
            'name' => 'Zzprob Everything Wrong 1L', 'brand_id' => $other->id, 'category_id' => $otherCategory->id,
            'price' => 500, 'stylist_price' => 0, 'cost_price' => 800, 'compare_at_price' => 400, 'quantity' => -2,
            'visible_to_guests' => false, 'visible_to_customers' => false, 'visible_to_stylists' => false,
        ]);
        $p->images()->update(['review_status' => 'needs_review']);
        $p->sale()->create(['sale_price' => 600, 'start_date' => now(), 'end_date' => now()->addDay()]);
        $p->translations()->createMany([
            ['locale' => 'mk', 'description' => 'Ova e makedonski tekst napishan so latinica bez kirilica'],
            ['locale' => 'en', 'description' => 'Same text in English and Albanian'],
            ['locale' => 'shq', 'description' => 'Same text in English and Albanian'],
        ]);
        $hiddenStock = Product::factory()->create(['name' => 'Zzprob Hidden Stock', 'quantity' => 4, 'visible_to_guests' => false, 'visible_to_customers' => false, 'visible_to_stylists' => false]);

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $rows = collect($this->withToken($admin->createToken('t')->plainTextToken)->getJson('/api/v1/admin/products/problems')->assertOk()->json('products'));

        $codes = $rows->firstWhere('id', $p->id)['codes'];
        foreach (['photo_needs_review', 'mk_not_cyrillic', 'brand_other', 'category_other', 'no_stylist_price', 'cost_above_price', 'compare_not_higher', 'sale_not_lower', 'negative_stock', 'hidden_all'] as $code) {
            $this->assertContains($code, $codes, $code);
        }
        $this->assertTrue(collect($codes)->contains(fn ($c) => str_starts_with($c, 'untranslated_')));
        $hidden = $rows->firstWhere('id', $hiddenStock->id)['codes'];
        $this->assertContains('stock_but_hidden', $hidden);
    }
}
