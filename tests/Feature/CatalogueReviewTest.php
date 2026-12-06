<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\FeatureService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Supplier price list vs catalogue: every pairing or new product is one admin decision. */
class CatalogueReviewTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    private Product $existing;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        app(FeatureService::class)->update(['supplier_list' => true]);
        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->existing = Product::factory()->create(['name' => 'Zzrev Repair Shampoo 250ml']);
    }

    private function install(): void
    {
        Storage::put('catalogue-review/supplier-comparison.json', json_encode([
            ['page' => 1, 'code' => 'A100', 'description' => 'REPAIR SHAMPOO 250', 'status' => 'exact', 'candidate_id' => $this->existing->id, 'candidate_name' => $this->existing->name],
            ['page' => 1, 'code' => 'A101', 'description' => 'REPAIR SHAMPOO 1000', 'status' => 'possible_size_or_legacy_variant', 'candidate_id' => $this->existing->id],
            ['page' => 2, 'code' => 'B200', 'description' => 'CURL CREAM', 'status' => 'ambiguous'],
            ['page' => 2, 'code' => 'C300', 'description' => 'SILVER MASK NEW', 'status' => 'missing'],
        ]));
    }

    private function asAdmin()
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->admin->createToken('t')->plainTextToken);
    }

    private function key(string $code): string
    {
        return collect($this->asAdmin()->getJson('/api/v1/admin/catalogue-review?per_page=100')->json('data'))->firstWhere('code', $code)['key'];
    }

    #[Test]
    public function without_the_data_file_the_page_says_so(): void
    {
        $this->asAdmin()->getJson('/api/v1/admin/catalogue-review')->assertStatus(503);
    }

    #[Test]
    public function the_list_counts_filters_searches_and_pages(): void
    {
        $this->install();

        $response = $this->asAdmin()->getJson('/api/v1/admin/catalogue-review')->assertOk();
        $this->assertSame(['total' => 4, 'confirmed' => 1, 'conflicts' => 1, 'ambiguous' => 1, 'missing' => 1, 'resolved' => 0], $response->json('meta.summary'));

        $codes = fn (string $q) => array_column($this->asAdmin()->getJson('/api/v1/admin/catalogue-review?' . $q)->json('data'), 'code');
        $this->assertSame(['A101'], $codes('status=conflict'));
        $this->assertSame(['C300'], $codes('status=missing'));
        $this->assertSame(['B200'], $codes('search=curl'));
        $this->assertSame(['A100'], $codes('search=zzrev'));
        $this->assertSame([], $codes('status=resolved'));

        $paged = $this->asAdmin()->getJson('/api/v1/admin/catalogue-review?per_page=1&page=2')->json('meta');
        $this->assertSame(10, $paged['per_page'], 'at least 10 per page');
        $this->assertSame(1, $this->asAdmin()->getJson('/api/v1/admin/catalogue-review?page=-3')->json('meta.current_page'));
    }

    #[Test]
    public function a_confirmed_match_pairs_the_supplier_code(): void
    {
        $this->install();

        $this->asAdmin()->postJson('/api/v1/admin/catalogue-review/' . $this->key('A100') . '/confirm-match')->assertOk();

        $this->assertSame('A100', $this->existing->fresh()->manufacturer_code);
        $resolved = $this->asAdmin()->getJson('/api/v1/admin/catalogue-review?status=resolved')->json('data');
        $this->assertSame('matched', $resolved[0]['decision']['type']);
    }

    #[Test]
    public function only_sure_matches_can_be_paired(): void
    {
        $this->install();

        $this->asAdmin()->postJson('/api/v1/admin/catalogue-review/' . $this->key('A101') . '/confirm-match')->assertStatus(422);
        $this->assertNull($this->existing->fresh()->manufacturer_code);
    }

    #[Test]
    public function a_missing_item_is_added_as_a_product_with_its_code(): void
    {
        $this->install();
        $payload = ['name' => 'Zzrev Silver Mask', 'price' => 1500, 'quantity' => 0, 'brand_id' => Brand::factory()->create()->id, 'category_id' => Category::factory()->create()->id];

        $id = $this->asAdmin()->postJson('/api/v1/admin/catalogue-review/' . $this->key('C300') . '/create-product', $payload)
            ->assertCreated()->json('data.product_id');

        $product = Product::findOrFail($id);
        $this->assertSame('C300', $product->manufacturer_code);
        $this->assertEquals(1350, $product->stylist_price, 'salon price defaults to 90%');

        $this->asAdmin()->postJson('/api/v1/admin/catalogue-review/' . $this->key('A100') . '/create-product', $payload)->assertStatus(422);
        $this->asAdmin()->postJson('/api/v1/admin/catalogue-review/' . $this->key('C300') . '/create-product', ['name' => 'x'])->assertStatus(422);
    }

    #[Test]
    public function an_item_can_be_dismissed_and_unknown_keys_are_not_found(): void
    {
        $this->install();

        $this->asAdmin()->postJson('/api/v1/admin/catalogue-review/' . $this->key('B200') . '/dismiss')->assertOk();
        $this->assertSame(1, $this->asAdmin()->getJson('/api/v1/admin/catalogue-review')->json('meta.summary.resolved'));

        $this->asAdmin()->postJson('/api/v1/admin/catalogue-review/' . sha1('nope') . '/dismiss')->assertNotFound();
    }
}
