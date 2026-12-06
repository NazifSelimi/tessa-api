<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\HairConcern;
use App\Models\HairType;
use App\Models\Item;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\ProductService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Admin product list filters, editing, deleting and related products for shoppers. */
class ProductAdminEdgeCasesTest extends TestCase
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

    private function names(string $query): array
    {
        return array_column($this->asAdmin()->getJson('/api/v1/admin/products?per_page=200&search=Zzadm&' . $query)->assertOk()->json('data'), 'name');
    }

    #[Test]
    public function the_admin_list_filters_by_price_stock_visibility_and_sale(): void
    {
        $cheap = Product::factory()->create(['name' => 'Zzadm Cheap', 'price' => 100, 'quantity' => 2]);
        Product::factory()->create(['name' => 'Zzadm Pricey', 'price' => 5000, 'quantity' => 50]);
        Product::factory()->create(['name' => 'Zzadm Empty', 'price' => 900, 'quantity' => 0]);
        Product::factory()->create(['name' => 'Zzadm Unpriced', 'price' => 0, 'stylist_price' => 0, 'quantity' => 5]);
        Product::factory()->create(['name' => 'Zzadm Hidden', 'price' => 300, 'visible_to_guests' => false, 'visible_to_customers' => false, 'visible_to_stylists' => false]);
        Product::factory()->create(['name' => 'Zzadm Salon', 'price' => 300, 'visible_to_guests' => false, 'visible_to_customers' => false, 'visible_to_stylists' => true]);
        $cheap->sale()->create(['sale_price' => 80, 'start_date' => now()->subDay(), 'end_date' => now()->addDay()]);

        $this->assertSame(['Zzadm Cheap'], $this->names('on_sale=1'));
        $this->assertContains('Zzadm Unpriced', $this->names('price_status=missing'));
        $this->assertNotContains('Zzadm Cheap', $this->names('price_status=missing'));
        $this->assertContains('Zzadm Cheap', $this->names('stock=low'));
        $this->assertNotContains('Zzadm Pricey', $this->names('stock=low'));
        $this->assertContains('Zzadm Empty', $this->names('stock=out'));
        $this->assertSame(['Zzadm Hidden'], $this->names('visibility=hidden'));
        $this->assertContains('Zzadm Salon', $this->names('visibility=limited'));
        $this->assertNotContains('Zzadm Salon', $this->names('visibility=everyone'));
        $this->assertContains('Zzadm Salon', $this->names('visibility=stylists'));
        $this->assertNotContains('Zzadm Salon', $this->names('visibility=customers'));
        $this->assertSame(['Zzadm Pricey'], $this->names('min_price=4000'));
        $this->assertNotContains('Zzadm Pricey', $this->names('max_price=1000'));
    }

    #[Test]
    public function the_admin_list_sorts_every_way(): void
    {
        Product::factory()->create(['name' => 'Zzadm A', 'price' => 300]);
        Product::factory()->create(['name' => 'Zzadm B', 'price' => 100]);
        $newest = Product::factory()->create(['name' => 'Zzadm C', 'price' => 200]);
        $newest->forceFill(['created_at' => now()->addMinute()])->save();

        $this->assertSame(['Zzadm C', 'Zzadm B', 'Zzadm A'], $this->names('sort=name_desc'));
        $this->assertSame(['Zzadm B', 'Zzadm C', 'Zzadm A'], $this->names('sort=price_asc'));
        $this->assertSame(['Zzadm A', 'Zzadm C', 'Zzadm B'], $this->names('sort=price_desc'));
        $this->assertSame('Zzadm C', $this->names('sort=newest')[0]);
        $this->assertSame('Zzadm C', $this->names('sort=featured')[0]);
        $this->asAdmin()->getJson('/api/v1/admin/products?sort=random')->assertStatus(422);
    }

    #[Test]
    public function related_products_respect_visibility_and_limits(): void
    {
        $category = Category::factory()->create();
        $main = Product::factory()->create(['category_id' => $category->id]);
        Product::factory()->count(3)->create(['category_id' => $category->id]);
        $salonOnly = Product::factory()->create(['category_id' => $category->id, 'stylist_only' => true, 'visible_to_guests' => false, 'visible_to_customers' => false]);
        $hiddenMain = Product::factory()->create(['category_id' => $category->id, 'visible_to_guests' => false, 'visible_to_customers' => false, 'visible_to_stylists' => false]);

        $ids = array_column($this->getJson("/api/v1/products/{$main->id}/related?limit=50")->assertOk()->json('data'), 'id');
        $this->assertCount(3, $ids);
        $this->assertNotContains((string) $main->id, array_map('strval', $ids));
        $this->assertNotContains((string) $salonOnly->id, array_map('strval', $ids));

        $this->assertCount(1, $this->getJson("/api/v1/products/{$main->id}/related?limit=-5")->json('data'));
        $this->getJson("/api/v1/products/{$hiddenMain->id}/related")->assertNotFound();
    }

    #[Test]
    public function a_product_with_orders_cannot_be_deleted(): void
    {
        $product = Product::factory()->create();
        Item::query()->insert(['order_id' => Order::factory()->create()->id, 'product_id' => $product->id, 'quantity' => 1, 'price' => 100, 'created_at' => now(), 'updated_at' => now()]);

        $this->asAdmin()->deleteJson("/api/v1/admin/products/{$product->id}")->assertStatus(400);
        $this->assertDatabaseHas('products', ['id' => $product->id]);
    }

    #[Test]
    public function deleting_a_product_removes_its_photos_translations_and_sale(): void
    {
        $product = Product::factory()->create();
        $product->translations()->create(['locale' => 'mk', 'description' => 'Опис']);
        $product->sale()->create(['sale_price' => 90, 'start_date' => now(), 'end_date' => now()->addDay()]);

        $this->asAdmin()->deleteJson("/api/v1/admin/products/{$product->id}")->assertOk();

        $this->assertDatabaseMissing('products', ['id' => $product->id]);
        $this->assertDatabaseMissing('images', ['product_id' => $product->id]);
        $this->assertDatabaseMissing('product_translations', ['product_id' => $product->id]);
        $this->asAdmin()->deleteJson('/api/v1/admin/products/999999999')->assertNotFound();
    }

    #[Test]
    public function setting_a_price_fills_an_empty_salon_price_at_90_percent(): void
    {
        $product = Product::factory()->create(['price' => 0, 'stylist_price' => 0]);

        $this->asAdmin()->putJson("/api/v1/admin/products/{$product->id}", ['price' => 1000])->assertOk();

        $this->assertEquals(900, $product->fresh()->stylist_price);
    }

    #[Test]
    public function an_uploaded_photo_replaces_the_old_ones(): void
    {
        Storage::fake('public');
        $product = Product::factory()->create();

        $this->asAdmin()->post("/api/v1/admin/products/{$product->id}", [
            '_method' => 'PUT', 'image' => UploadedFile::fake()->image('new.jpg', 800, 800),
        ], ['Accept' => 'application/json'])->assertOk();

        $names = $product->images()->pluck('name')->all();
        $this->assertNotEmpty($names);
        $this->assertFalse(collect($names)->contains(fn ($n) => str_starts_with($n, 'test/')), 'old factory photo is gone');
    }

    #[Test]
    public function a_new_product_with_a_photo_gets_its_photo(): void
    {
        Storage::fake('public');

        $id = $this->asAdmin()->post('/api/v1/admin/products', [
            'name' => 'Zzadm Upload', 'price' => 500, 'quantity' => 3,
            'brand_id' => Brand::factory()->create()->id, 'category_id' => Category::factory()->create()->id,
            'image' => UploadedFile::fake()->image('p.png', 600, 600),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        $this->assertGreaterThan(0, Product::findOrFail($id)->images()->count());
        $this->assertEquals(450, Product::findOrFail($id)->stylist_price);
    }

    #[Test]
    public function bulk_update_moves_products_and_changes_who_sees_them(): void
    {
        $a = Product::factory()->create();
        $b = Product::factory()->create();
        $category = Category::factory()->create();

        $this->asAdmin()->postJson('/api/v1/admin/products/bulk-update', [
            'product_ids' => [$a->id, $b->id],
            'updates' => ['category_id' => $category->id, 'visible_to' => ['stylists']],
        ])->assertOk()->assertJsonPath('data.updated', 2)->assertJsonPath('data.failed', 0);

        $this->assertSame($category->id, $a->fresh()->category_id);
        $this->assertFalse((bool) $b->fresh()->visible_to_customers);
        $this->assertTrue((bool) $b->fresh()->visible_to_stylists);

        $this->asAdmin()->postJson('/api/v1/admin/products/bulk-update', ['product_ids' => [999999999], 'updates' => []])->assertStatus(422);
        $this->asAdmin()->postJson('/api/v1/admin/products/bulk-update', ['product_ids' => [$a->id], 'updates' => ['visible_to' => ['aliens']]])->assertStatus(422);
    }

    // ------------------------------------------------- the service directly

    #[Test]
    public function the_service_sets_and_clears_a_sale(): void
    {
        $product = Product::factory()->create();
        $service = app(ProductService::class);

        $service->update($product, ['sale' => ['sale_price' => 15, 'start_date' => now(), 'end_date' => now()->addWeek()]]);
        $this->assertEquals(15, $product->fresh()->sale->sale_price);

        $service->update($product, ['sale' => []]);
        $this->assertNull($product->fresh()->sale);
    }

    #[Test]
    public function the_service_saves_a_plain_photo_name_tags_and_translations(): void
    {
        $product = Product::factory()->create();
        $type = HairType::factory()->create();
        $concern = HairConcern::factory()->create();
        $service = app(ProductService::class);

        $service->update($product, [
            'image' => 'products/plain-name.webp',
            'hair_type_ids' => [$type->id],
            'hair_concern_ids' => [$concern->id],
            'translations' => [['locale' => 'mk', 'description' => 'Македонски опис'], ['locale' => 'en', 'description' => 'English']],
        ]);

        $this->assertSame(['products/plain-name.webp'], $product->images()->pluck('name')->all());
        $this->assertSame(1, $product->hairTypes()->count());
        $this->assertSame(1, $product->hairConcerns()->count());

        app()->setLocale('mk');
        $this->assertSame('Македонски опис', $product->fresh()->description);

        $service->update($product, ['translations' => [['locale' => 'mk', 'description' => ''], ['description' => 'no locale']]]);
        $this->assertSame(['en'], $product->translations()->pluck('locale')->all(), 'an emptied language is removed');
    }
}
