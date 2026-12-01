<?php

namespace Tests\Feature;

use App\Models\Bundle;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Admin writes shop text in MK, SQ and EN; an empty language falls back to English. */
class AdminTranslatedTextTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::put('features', json_encode(['content_blocks' => true, 'bundles' => true]));
    }

    private function admin(): string
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN])->createToken('t')->plainTextToken;
    }

    #[Test]
    public function sections_show_each_language_and_fall_back_to_english()
    {
        $this->withToken($this->admin())->postJson('/api/v1/admin/content-blocks', [
            'key' => 'test.multilang', 'page' => 'testpage', 'section' => 'main', 'kind' => 'rich_text',
            'is_published' => true, 'sort_order' => 0,
            'translations' => [
                'mk' => ['title' => 'Наслов', 'body' => 'Текст'],
                'en' => ['title' => 'Title', 'body' => 'Text', 'action_label' => 'Shop'],
                'shq' => ['title' => ''],
            ],
            'items' => [['title' => 'Card', 'translations' => ['mk' => ['title' => 'Картичка']]]],
        ])->assertCreated()->assertJsonPath('data.translations.mk.title', 'Наслов');
        $this->app['auth']->forgetGuards();

        $get = fn (string $locale) => $this->getJson("/api/v1/content-blocks?page=testpage&locale=$locale")->json('data.0');

        $mk = $get('mk');
        $this->assertSame('Наслов', $mk['title']);
        $this->assertSame('Shop', $mk['actionLabel']);
        $this->assertSame('Картичка', $mk['items'][0]['title']);

        $sq = $get('shq');
        $this->assertSame('Title', $sq['title']);
        $this->assertSame('Card', $sq['items'][0]['title']);
    }

    #[Test]
    public function bundles_show_the_name_in_the_shoppers_language()
    {
        Bundle::query()->update(['is_active' => false]);
        $this->withToken($this->admin())->postJson('/api/v1/admin/bundles', [
            'name' => 'Colour deal', 'audience' => 'all', 'promotion_type' => 'percentage', 'discount_percentage' => 10,
            'is_active' => true,
            'products' => [['product_id' => Product::factory()->create()->id, 'quantity' => 1]],
            'translations' => ['mk' => ['name' => 'Попуст на бои'], 'en' => ['name' => 'Colour deal', 'description' => 'Save 10%']],
        ])->assertCreated();
        $this->app['auth']->forgetGuards();

        $this->assertSame('Colour deal', Bundle::latest('id')->first()->name);
        $mk = $this->getJson('/api/v1/bundles?locale=mk')->json('data.0');
        $this->assertSame('Попуст на бои', $mk['name']);
        $this->assertSame('Save 10%', $mk['description']);
        $this->assertSame('Colour deal', $this->getJson('/api/v1/bundles?locale=shq')->json('data.0.name'));
    }
}
