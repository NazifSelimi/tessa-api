<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Shoppers reported "no products": searches, empty categories and the request limit. */
class FindProductsTest extends TestCase
{
    use DatabaseTransactions;

    private function product(string $name, string $brand, string $category, array $extra = []): Product
    {
        return Product::factory()->create([
            'name' => $name,
            'brand_id' => Brand::firstOrCreate(['name' => $brand])->id,
            'category_id' => Category::firstOrCreate(['name' => $category])->id,
            'price' => 500,
            'stylist_price' => 400,
        ] + $extra);
    }

    public static function searches(): array
    {
        $shampoo = 'QA Gentle Wash';
        $mask = 'QA Deep Care';
        $colour = 'QA 7.1 Ash';

        return array_map(fn (array $case) => [$case[0], $case[1]], [
            ['шампон', $shampoo], ['Шампони', $shampoo], ['sampon', $shampoo], ['šampon', $shampoo], ['shampon', $shampoo],
            ['shampo', $shampoo], ['shampoos', $shampoo], ['шампон за коса', $shampoo], ['shampo për flokë', $shampoo],
            ['маска', $mask], ['маски', $mask], ['maskë', $mask], ['maske', $mask], ['masks', $mask], ['маска фанола', $mask],
            ['боја за коса', $colour], ['ngjyrë flokësh', $colour], ['hair colour', $colour], ['hair color', $colour], ['боја 7.1', $colour],
        ]);
    }

    #[Test]
    #[DataProvider('searches')]
    public function a_search_in_any_shop_language_finds_the_right_products(string $search, string $expected): void
    {
        $this->product('QA Gentle Wash', 'Fanola', 'Shampoo');
        $this->product('QA Deep Care', 'Fanola', 'Mask');
        $this->product('QA 7.1 Ash', 'Fanola', 'Hair Color');

        $names = collect($this->getJson('/api/v1/products?perPage=500&search=' . urlencode($search))->assertOk()->json('data'))
            ->pluck('name')->filter(fn (string $name) => str_starts_with($name, 'QA '))->values()->all();

        $this->assertSame([$expected], $names);
    }

    #[Test]
    public function every_category_name_shown_in_the_shop_finds_that_category(): void
    {
        // The names shoppers see (categoryNames in the shop's mk.json and shq.json).
        $shown = [
            'Боја за коса' => 'Hair Color',
            'Шампон' => 'Shampoo',
            'Маска' => 'Mask',
            'Активатор' => 'Activator',
            'Спреј' => 'Spray',
            'Флуид' => 'Fluid',
            'Лосион' => 'Lotion',
            'Русило и одбојување' => 'Bleach and De Color',
            'Тестер' => 'Tester',
            'Филер' => 'Filler',
            'Маска во боја' => 'Color Mask',
            'Стилизирање' => 'Styling',
            'Хидроген' => 'Hydrogen Peroxide',
            'Регенератор' => 'Conditioner',
            'Сетови' => 'Sets',
            'Друго' => 'Other',
            'Ngjyrë flokësh' => 'Hair Color',
            'Shampo' => 'Shampoo',
            'Maskë' => 'Mask',
            'Aktivizues' => 'Activator',
            'Sprej' => 'Spray',
            'Fluid' => 'Fluid',
            'Locion' => 'Lotion',
            'Zbardhues dhe heqës ngjyre' => 'Bleach and De Color',
            'Tester' => 'Tester',
            'Filler' => 'Filler',
            'Maskë me ngjyrë' => 'Color Mask',
            'Stilim' => 'Styling',
            'Oksidant' => 'Hydrogen Peroxide',
            'Balsam' => 'Conditioner',
            'Sete' => 'Sets',
            'Të tjera' => 'Other',
        ];

        foreach ($shown as $label => $category) {
            $this->product('QA ' . md5($category), 'QA brand', $category);
            $names = collect($this->getJson('/api/v1/products?perPage=500&search=' . urlencode($label))->assertOk()->json('data'))->pluck('name');
            $this->assertContains('QA ' . md5($category), $names, "$label should find $category");
        }
    }

    #[Test]
    public function brand_names_match_in_cyrillic_and_with_a_doubled_letter(): void
    {
        $this->product('QA Gentle Wash', 'Fanola', 'Shampoo');

        foreach (['фанола', 'fanolla', 'FANOLA'] as $search) {
            $this->assertContains('QA Gentle Wash', collect($this->getJson('/api/v1/products?perPage=500&search=' . urlencode($search))->json('data'))->pluck('name'), $search);
        }
        $this->getJson('/api/v1/products?search=' . urlencode('нештонепостоечко'))->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/products?search=' . urlencode('%'))->assertOk()->assertJsonPath('meta.total', 0);
    }

    #[Test]
    public function categories_say_how_many_products_the_viewer_can_buy(): void
    {
        $category = Category::factory()->create(['name' => 'QA salon only']);
        Product::factory()->create(['category_id' => $category->id, 'price' => 500, 'stylist_price' => 400])
            ->setVisibleTo(['stylists'])->save();
        $stylist = User::factory()->create(['role' => User::ROLE_STYLIST])->createToken('test')->plainTextToken;

        $count = fn ($response) => collect($response->assertOk()->json('data'))->firstWhere('name', 'QA salon only')['productCount'];

        $this->assertSame(0, $count($this->getJson('/api/v1/categories')));
        $this->assertSame(1, $count($this->withToken($stylist)->getJson('/api/v1/categories')));
    }

    #[Test]
    public function browsing_has_room_for_a_shared_connection_and_people_signed_in_have_their_own_limit(): void
    {
        $this->getJson('/api/v1/brands')->assertOk()->assertHeader('X-RateLimit-Limit', 300)->assertHeader('X-RateLimit-Remaining', 299);

        $token = User::factory()->create()->createToken('test')->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/brands')->assertOk()->assertHeader('X-RateLimit-Remaining', 299);

        // An unknown token does not get a fresh limit of its own.
        $this->withToken('made-up')->getJson('/api/v1/brands')->assertUnauthorized()->assertHeader('X-RateLimit-Remaining', 298);
        $this->flushHeaders();
        $this->postJson('/api/v1/cart/quote', [])->assertHeader('X-RateLimit-Limit', 60);
    }
}
