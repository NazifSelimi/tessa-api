<?php

namespace Tests\Feature;

use App\Models\Bundle;
use App\Models\Product;
use App\Models\ProductFamily;
use App\Models\Setting;
use App\Services\OfferAuditor;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The offers:audit check on offers that are broken, not running or overlapping. */
class OfferAuditorEdgeCasesTest extends TestCase
{
    use DatabaseTransactions;

    private Product $a;

    private Product $b;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::put('pricing.cost_percentage', 65);
        Setting::put('pricing.min_margin_percentage', 15);
        Setting::put('pricing.max_discount_percentage', 40);
        Setting::put('features', json_encode(['bundles' => true, 'colour_deals' => true, 'profit_protection' => false]));
        Bundle::query()->update(['is_active' => false]);
        $this->a = Product::factory()->create(['name' => 'Zzaud Shampoo', 'price' => 1000, 'stylist_price' => 600, 'cost_price' => 200, 'quantity' => 100]);
        $this->b = Product::factory()->create(['name' => 'Zzaud Mask', 'price' => 500, 'stylist_price' => 300, 'cost_price' => 100, 'quantity' => 100]);
    }

    private function offer(array $attributes, array $lines = []): Bundle
    {
        $bundle = Bundle::create($attributes + ['name' => 'Zz ' . Str::random(5), 'is_active' => true, 'is_dynamic' => false, 'audience' => 'all']);
        $bundle->products()->sync($lines);

        return $bundle->fresh();
    }

    private function deal(array $attributes, array $lines = []): Bundle
    {
        return $this->offer($attributes + ['promotion_type' => Bundle::MIX_MATCH, 'audience' => 'all'], $lines);
    }

    private function audit(Bundle ...$bundles): array
    {
        return app(OfferAuditor::class)->audit(new Collection($bundles));
    }

    private function whys(array $report, Bundle $bundle): string
    {
        return collect($report['rows'])->where('bundleId', (string) $bundle->id)->pluck('why')->flatten()->implode(' | ');
    }

    #[Test]
    public function offers_that_are_not_running_are_skipped_with_the_reason(): void
    {
        $off = $this->offer(['promotion_type' => 'percentage', 'discount_percentage' => 10, 'is_active' => false], [$this->a->id => ['quantity' => 1]]);
        $later = $this->offer(['promotion_type' => 'percentage', 'discount_percentage' => 10, 'starts_at' => now()->addWeek()], [$this->a->id => ['quantity' => 1]]);
        $over = $this->offer(['promotion_type' => 'percentage', 'discount_percentage' => 10, 'ends_at' => now()->subDay()], [$this->a->id => ['quantity' => 1]]);

        $report = $this->audit($off, $later, $over);

        $this->assertStringContainsString('switched off', $this->whys($report, $off));
        $this->assertStringContainsString('starts ' . now()->addWeek()->toDateString(), $this->whys($report, $later));
        $this->assertStringContainsString('ended ' . now()->subDay()->toDateString(), $this->whys($report, $over));
        $this->assertFalse(OfferAuditor::hasWrong($report));
    }

    #[Test]
    public function an_offer_without_products_is_wrong(): void
    {
        $empty = $this->offer(['promotion_type' => 'percentage', 'discount_percentage' => 10]);

        $report = $this->audit($empty);

        $this->assertStringContainsString('offer has no products', $this->whys($report, $empty));
        $this->assertTrue(OfferAuditor::hasWrong($report));
    }

    #[Test]
    public function a_discount_above_the_cap_is_wrong(): void
    {
        $big = $this->offer(['promotion_type' => 'percentage', 'discount_percentage' => 60], [$this->a->id => ['quantity' => 1], $this->b->id => ['quantity' => 1]]);

        $this->assertStringContainsString('cut by the 40% discount cap', $this->whys($this->audit($big), $big), 'the cart caps it');

        Setting::put('pricing.max_discount_percentage', 60);
        $this->assertStringContainsString('above 40%', $this->whys($this->audit($big), $big), 'a raised cap is still flagged');
    }

    #[Test]
    public function pick_any_deals_are_skipped_when_switched_off(): void
    {
        Setting::put('features', json_encode(['bundles' => true, 'colour_deals' => false]));
        $deal = $this->deal(['tiers' => [['min' => 3, 'percent' => 10]]], [$this->a->id => ['quantity' => 1]]);

        $this->assertStringContainsString('switched off on /admin/features', $this->whys($this->audit($deal), $deal));
    }

    #[Test]
    public function broken_deals_are_wrong(): void
    {
        $noSteps = $this->deal(['tiers' => []], [$this->a->id => ['quantity' => 1]]);
        $unpriced = Product::factory()->create(['price' => 0, 'stylist_price' => 0, 'quantity' => 10]);
        $noPrice = $this->deal(['tiers' => [['min' => 2, 'percent' => 10]]], [$unpriced->id => ['quantity' => 1]]);
        $noGifts = $this->deal(['tiers' => [['min' => 2, 'gift' => true, 'gift_qty' => 1]]], [$this->a->id => ['quantity' => 1]]);
        $ghostGift = $this->deal(['tiers' => [['min' => 2, 'gift_ids' => [999999999]]]], [$this->a->id => ['quantity' => 1]]);

        $report = $this->audit($noSteps, $noPrice, $noGifts, $ghostGift);

        $this->assertStringContainsString('deal has no steps', $this->whys($report, $noSteps));
        $this->assertStringContainsString('no product the deal counts has a price', $this->whys($report, $noPrice));
        $this->assertStringContainsString('no gift products', $this->whys($report, $noGifts));
        $this->assertStringContainsString('does not exist', $this->whys($report, $ghostGift));
    }

    #[Test]
    public function a_working_deal_with_a_gift_is_ok(): void
    {
        $gift = Product::factory()->create(['name' => 'Zzaud Gift Brush', 'price' => 200, 'stylist_price' => 150, 'quantity' => 50]);
        $deal = $this->deal(['tiers' => [['min' => 2, 'percent' => 10], ['min' => 4, 'gift_ids' => [$gift->id]]]], [$this->a->id => ['quantity' => 1], $this->b->id => ['quantity' => 1]]);

        $report = $this->audit($deal);

        $this->assertNotEmpty(collect($report['rows'])->where('bundleId', (string) $deal->id)->all());
        $this->assertFalse(OfferAuditor::hasWrong($report), $this->whys($report, $deal));
    }

    #[Test]
    public function products_in_two_offers_and_colour_lines_in_two_deals_are_listed(): void
    {
        $family = ProductFamily::query()->create(['name' => 'Zzaud Colour Line', 'slug' => 'zzaud-colour-line-' . Str::random(4), 'brand_id' => $this->a->brand_id, 'category_id' => $this->a->category_id]);
        $shade = Product::factory()->create(['product_family_id' => $family->id, 'price' => 400, 'stylist_price' => 250, 'quantity' => 30]);
        $one = $this->offer(['promotion_type' => 'percentage', 'discount_percentage' => 10], [$this->a->id => ['quantity' => 1], $shade->id => ['quantity' => 1]]);
        $two = $this->offer(['promotion_type' => 'percentage', 'discount_percentage' => 15], [$this->a->id => ['quantity' => 1], $this->b->id => ['quantity' => 1]]);
        $dealA = $this->deal(['tiers' => [['min' => 3, 'percent' => 10]], 'product_family_id' => $family->id]);
        $dealB = $this->deal(['tiers' => [['min' => 6, 'percent' => 15]], 'product_family_ids' => [$family->id], 'is_active' => false]);

        $report = $this->audit($one, $two, $dealA, $dealB);

        $overlaps = collect($report['overlaps']);
        $this->assertNotNull($overlaps->firstWhere('productId', $this->a->id));
        $line = $overlaps->firstWhere('productId', 'line ' . $family->id);
        $this->assertNotNull($line);
        $this->assertStringContainsString('Zzaud Colour Line', $line['product']);
        $this->assertSame(1, $line['runningCount']);
        $this->assertTrue(collect($line['offers'])->contains(fn ($o) => str_contains($o, 'not running')));

        $markdown = OfferAuditor::markdown($report, 'Zz audit');
        $this->assertStringContainsString('# Zz audit', $markdown);
        $this->assertStringContainsString('## Products in more than one offer or deal', $markdown);
        $this->assertStringContainsString('every shade of Zzaud Colour Line', $markdown);
    }

    #[Test]
    public function the_report_says_none_when_nothing_overlaps(): void
    {
        $only = $this->offer(['promotion_type' => 'percentage', 'discount_percentage' => 10, 'name' => 'Zz | pipe'], [$this->b->id => ['quantity' => 2]]);

        $markdown = OfferAuditor::markdown($this->audit($only), 'Alone');

        $this->assertStringContainsString("None.\n", $markdown);
        $this->assertStringContainsString('Zz \\| pipe', $markdown, 'table cells escape the | sign');
    }
}
