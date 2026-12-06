<?php

namespace Tests\Unit;

use App\Support\ProductCollectionMatcher as M;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Which Fanola-family products land in "Blonde and Tone", and which only get flagged. */
class ProductCollectionMatcherEdgeCasesTest extends TestCase
{
    #[Test]
    public function the_six_collections_have_unique_slugs_and_order(): void
    {
        $definitions = M::definitions();

        $this->assertCount(6, $definitions);
        $this->assertSame(array_unique(array_column($definitions, 'slug')), array_column($definitions, 'slug'));
        $priorities = array_column($definitions, 'sort_priority');
        $sorted = $priorities;
        sort($sorted);
        $this->assertSame($sorted, $priorities);
        foreach ($definitions as $definition) {
            $this->assertTrue($definition['is_active']);
            $this->assertNotEmpty($definition['supported_category_names']);
        }
    }

    public static function confirmed(): array
    {
        return [
            'shampoo' => ['Fanola', 'Shampoo', 'No Yellow Shampoo 350ml', 'maintenance or toning'],
            'conditioner' => ['Fanola', 'Conditioner', 'Real Silver Conditioner', 'maintenance or toning'],
            'foam' => ['No Yellow Color', 'Other', 'No Yellow Incredible Foam', 'Blonde and Tone name'],
            'toner' => ['Fanola', 'Hair Color', 'Toner Silver 100ml', 'blonde or toner technical'],
            'bleach' => ['Fanola', 'Bleach and De Color', 'Lightener Blue 450g', 'blonding or lightening'],
            'brand in name' => ['', ' SHAMPOO ', 'FANOLA No Orange Shampoo', 'maintenance or toning'],
        ];
    }

    #[Test]
    #[DataProvider('confirmed')]
    public function clear_names_are_confirmed(string $brand, string $category, string $name, string $note): void
    {
        $match = M::matchBlondeAndTone($brand, $category, $name);

        $this->assertSame('blonde-and-tone', $match['collection_slug']);
        $this->assertSame(M::STATUS_CONFIRMED, $match['mapping_status']);
        $this->assertStringContainsString($note, $match['notes']);
    }

    public static function uncertain(): array
    {
        return [
            'blonde colour' => ['Fanola', 'Hair Color', '10.0 Blonde', 'without a clear launch-safe placement'],
            'fiber fix' => ['Fanola', 'Treatment', 'Fiber Fix Bond', 'Fiber Fix'],
            'hydrogen violet' => ['Fanola', 'Hydrogen Peroxide', 'Hydrogen Violet 20 vol', 'tone-adjacent'],
        ];
    }

    #[Test]
    #[DataProvider('uncertain')]
    public function unclear_names_are_only_flagged(string $brand, string $category, string $name, string $note): void
    {
        $match = M::matchBlondeAndTone($brand, $category, $name);

        $this->assertSame(M::STATUS_UNCERTAIN, $match['mapping_status']);
        $this->assertStringContainsString($note, $match['notes']);
    }

    #[Test]
    public function other_products_are_left_alone(): void
    {
        $this->assertNull(M::matchBlondeAndTone('Fanola', 'Shampoo', ''));
        $this->assertNull(M::matchBlondeAndTone(null, null, null));
        $this->assertNull(M::matchBlondeAndTone('Inebrya', 'Shampoo', 'No Yellow Shampoo'));
        $this->assertNull(M::matchBlondeAndTone('Fanola', 'Shampoo', 'Curly Shine Shampoo'));
        $this->assertNull(M::matchBlondeAndTone('Fanola', 'Other', 'Styling Gel'));
        $this->assertNull(M::matchBlondeAndTone('Fanola', 'Bleach and De Color', 'Developer Cream'));
        $this->assertNull(M::matchBlondeAndTone('Fanola', 'Brushes', 'Round Brush'));
    }
}
