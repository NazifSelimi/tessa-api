<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductCollection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** sitemap.xml for Google: valid XML, every language, only products guests may see. */
class SitemapTest extends TestCase
{
    use DatabaseTransactions;

    private function sitemap(): \SimpleXMLElement
    {
        $response = $this->get('/sitemap.xml')->assertOk();
        $this->assertStringStartsWith('application/xml', $response->headers->get('Content-Type'));
        $xml = simplexml_load_string($response->getContent());
        $this->assertNotFalse($xml, 'sitemap must be valid XML');

        return $xml;
    }

    private function locs(): array
    {
        return array_map('strval', $this->sitemap()->xpath('//*[local-name()="loc"]'));
    }

    #[Test]
    public function the_main_pages_are_listed_in_all_three_languages(): void
    {
        $base = rtrim((string) config('tessa.site_url', 'https://tessa.mk'), '/');
        $locs = $this->locs();

        foreach (['mk', 'sq', 'en'] as $locale) {
            $this->assertContains("$base/$locale", $locs);
            $this->assertContains("$base/$locale/shop", $locs);
            $this->assertContains("$base/$locale/contact", $locs);
        }
    }

    #[Test]
    public function every_page_names_its_other_languages_and_a_default(): void
    {
        $xml = $this->sitemap();
        $first = $xml->xpath('//*[local-name()="url"]')[0];
        $langs = array_map(fn ($l) => (string) $l['hreflang'], $first->xpath('*[local-name()="link"]'));

        $this->assertSame(['mk', 'sq', 'en', 'x-default'], $langs);
    }

    #[Test]
    public function visible_products_are_listed_and_hidden_ones_are_not(): void
    {
        $visible = Product::factory()->create(['quantity' => 5]);
        $salonOnly = Product::factory()->create(['stylist_only' => true, 'visible_to_guests' => false, 'visible_to_customers' => false]);
        $hidden = Product::factory()->create(['visible_to_guests' => false]);

        $locs = implode("\n", $this->locs());

        $this->assertStringContainsString('/product/' . $visible->id . "\n", $locs . "\n");
        $this->assertStringNotContainsString('/product/' . $salonOnly->id . "\n", $locs . "\n");
        $this->assertStringNotContainsString('/product/' . $hidden->id . "\n", $locs . "\n");
    }

    #[Test]
    public function collections_are_listed_and_special_characters_are_escaped(): void
    {
        ProductCollection::query()->create([
            'slug' => 'curls&waves',
            'name' => 'Curls & Waves',
            'sort_priority' => 1,
        ] + $this->collectionDefaults());

        $body = $this->get('/sitemap.xml')->getContent();

        $this->assertStringContainsString('/collections/curls&amp;waves', $body);
        $this->assertNotFalse(simplexml_load_string($body));
    }

    private function collectionDefaults(): array
    {
        $columns = \Illuminate\Support\Facades\Schema::getColumnListing('product_collections');
        $defaults = [];
        foreach (['title' => 'Curls & Waves', 'rules' => '{}', 'is_active' => 1, 'description' => ''] as $column => $value) {
            if (in_array($column, $columns, true)) {
                $defaults[$column] = $value;
            }
        }

        return $defaults;
    }
}
