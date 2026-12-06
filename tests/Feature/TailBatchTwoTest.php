<?php

namespace Tests\Feature;

use App\Mail\NewOrderAdminMail;
use App\Models\Brand;
use App\Models\Bundle;
use App\Models\Category;
use App\Models\EmailLog;
use App\Models\HairConcern;
use App\Models\HairType;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\CatalogImageCandidateDiscovery;
use App\Services\FeatureService;
use App\Services\Mail\EmailService;
use App\Services\PricingService;
use App\Services\RecommendationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** More rarely used paths: offer import, pricing floors, offer availability, discovery errors, audits. */
class TailBatchTwoTest extends TestCase
{
    use DatabaseTransactions;

    private function offersFile(array $data): string
    {
        $relative = 'storage/app/zz-offers-' . Str::random(6) . '.json';
        File::put(base_path($relative), json_encode($data));

        return $relative;
    }

    #[Test]
    public function the_offer_import_refuses_empty_lists_and_unknown_products(): void
    {
        $this->artisan('offers:import', ['file' => 'storage/app/no-such.json'])->expectsOutputToContain('No offers in')->assertFailed();

        $empty = $this->offersFile(['offers' => []]);
        $this->artisan('offers:import', ['file' => $empty])->assertFailed();

        $unknown = $this->offersFile(['offers' => [['name' => 'Zz', 'products' => [['product_id' => 999999999, 'quantity' => 1]]]]]);
        $this->artisan('offers:import', ['file' => $unknown])->expectsOutputToContain('Unknown product ids: 999999999')->assertFailed();

        File::delete([base_path($empty), base_path($unknown)]);
    }

    #[Test]
    public function the_offer_import_adds_step_gifts_and_turns_replaced_offers_into_drafts(): void
    {
        $pool = Product::factory()->create(['price' => 900, 'stylist_price' => 500]);
        $gift = Product::factory()->create(['price' => 200, 'stylist_price' => 100]);
        $old = Bundle::create(['name' => 'Zz Old Offer', 'is_active' => true, 'is_dynamic' => false, 'audience' => 'stylist', 'promotion_type' => 'percentage', 'discount_percentage' => 5]);
        $file = $this->offersFile([
            'audience' => 'stylist',
            'offers' => [['name' => 'Zz Pick Any ' . Str::random(4), 'promotion_type' => Bundle::MIX_MATCH, 'pool' => [$pool->id],
                'tiers' => [['min' => 3, 'gift_ids' => [$gift->id]]]]],
            'deactivate' => ['Zz Old Offer'],
        ]);

        $this->artisan('offers:import', ['file' => $file, '--dry-run' => true])->assertSuccessful();
        $this->assertTrue((bool) $old->fresh()->is_active);

        $this->artisan('offers:import', ['file' => $file])->assertSuccessful();
        $this->assertFalse((bool) $old->fresh()->is_active);
        File::delete(base_path($file));
    }

    #[Test]
    public function the_profit_floor_uses_the_price_when_the_cost_is_unknown(): void
    {
        app(FeatureService::class)->update(['profit_protection' => true]);

        $this->assertSame(750.0, app(PricingService::class)->floorUnitPrice(750.0, null, app(PricingService::class)->settings()));
    }

    #[Test]
    public function checkout_refuses_a_product_without_a_price(): void
    {
        $free = Product::factory()->create(['price' => 0, 'stylist_price' => 0, 'quantity' => 5]);

        $this->postJson('/api/v1/checkout', [
            'items' => [['product_id' => $free->id, 'qty' => 1]],
            'shipping_address' => ['firstName' => 'A', 'lastName' => 'B', 'email' => 'a@example.com', 'phone' => '070', 'address' => 'S', 'city' => 'C', 'zip' => '1'],
        ])->assertStatus(422);
        $this->assertSame(5, (int) $free->fresh()->quantity);
    }

    #[Test]
    public function an_offer_is_only_available_while_running_and_for_its_audience(): void
    {
        $customer = User::factory()->create();
        $stylist = User::factory()->create(['role' => User::ROLE_STYLIST]);
        $make = fn (array $a) => Bundle::make($a + ['is_active' => true, 'is_dynamic' => false, 'audience' => 'all']);

        $this->assertFalse($make(['is_active' => false])->isAvailableFor($customer));
        $this->assertFalse($make(['starts_at' => now()->addDay()])->isAvailableFor($customer));
        $this->assertFalse($make(['ends_at' => now()->subDay()])->isAvailableFor($customer));
        $this->assertTrue($make(['audience' => 'stylist'])->isAvailableFor(User::factory()->make(['role' => User::ROLE_ADMIN])));
        $this->assertTrue($make(['audience' => 'stylist'])->isAvailableFor($stylist));
        $this->assertFalse($make(['audience' => 'stylist'])->isAvailableFor($customer));
        $this->assertFalse($make(['audience' => 'customer'])->isAvailableFor($stylist));
        $this->assertSame([], Bundle::create(['name' => 'Zz Empty', 'is_active' => true, 'is_dynamic' => false, 'audience' => 'all'])->overlappingOffers());
    }

    #[Test]
    public function the_quiz_boosts_featured_products_and_prefers_the_usual_size(): void
    {
        $type = HairType::factory()->create();
        $plain = Product::factory()->create(['name' => 'Zzrec Plain Shampoo', 'quiz_step' => 'shampoo', 'quiz_mode' => 'auto', 'quantity' => 5]);
        $featured = Product::factory()->create(['name' => 'Zzrec Star Shampoo', 'quiz_step' => 'shampoo', 'quiz_mode' => 'featured', 'quantity' => 5]);
        $plain->hairTypes()->attach($type->id);
        $featured->hairTypes()->attach($type->id);

        $ids = collect(app(RecommendationService::class)->getRecommendations([$type->id], [], [])['products'])->pluck('id')->all();

        $this->assertContains($featured->id, $ids);
        $this->assertLessThan(
            array_search($plain->id, $ids, true) === false ? PHP_INT_MAX : array_search($plain->id, $ids, true),
            array_search($featured->id, $ids, true),
            'the featured product ranks first'
        );
        $method = new \ReflectionMethod(RecommendationService::class, 'matchingBundles');
        $this->assertCount(0, $method->invoke(app(RecommendationService::class), [], [], 'customer'));
    }

    #[Test]
    public function emails_for_the_shop_are_english_and_subjects_are_read_safely(): void
    {
        $mail = new NewOrderAdminMail(Order::factory()->create());
        EmailService::prepare($mail);
        $this->assertSame('en', $mail->locale);

        $broken = new class extends \Illuminate\Mail\Mailable {
            public $subject = 'Fallback subject';

            public function envelope(): \Illuminate\Mail\Mailables\Envelope
            {
                throw new \RuntimeException('no envelope');
            }
        };
        $this->assertSame('Fallback subject', app(EmailService::class)->subjectOf($broken));

        $sent = EmailLog::query()->forceCreate(['type' => 't', 'to_email' => 'a@example.com', 'subject' => 's', 'status' => EmailLog::STATUS_SENT, 'attempts' => 1, 'payload' => 'x']);
        $this->assertSame(EmailLog::STATUS_SENT, app(EmailService::class)->retry($sent)->status);
    }

    #[Test]
    public function discovery_reports_unreachable_sitemaps_and_failed_downloads(): void
    {
        Http::fake([
            'www.fanola.it/sitemap.xml' => Http::response('', 503),
            'img.example/*' => Http::response('', 404),
        ]);
        $dir = storage_path('app/zz-discovery-' . Str::random(4));
        File::ensureDirectoryExists($dir . '/source-images');
        $discovery = new CatalogImageCandidateDiscovery($dir);
        $product = Product::factory()->create([
            'name' => 'Fanola Something Long', 'brand_id' => Brand::query()->firstOrCreate(['name' => 'Fanola'])->id,
            'category_id' => Category::query()->firstOrCreate(['name' => 'Shampoo'])->id,
        ]);

        $this->assertSame([], $discovery->discover($product));
        $this->assertSame('HTTP 503', $discovery->failures()['https://www.fanola.it/sitemap.xml']);
        $this->assertSame('HTTP 404', $discovery->downloadAndValidate('https://img.example/a.png', 'a')['validation_notes']);
        File::deleteDirectory($dir);
    }

    #[Test]
    public function a_colour_product_with_a_manufacturer_page_still_needs_review(): void
    {
        Http::fake([
            'www.fanola.it/sitemap.xml' => Http::response('<urlset><url><loc>https://www.fanola.it/en/product/fanola-color-copper-blonde/</loc></url></urlset>'),
            'www.fanola.it/en/product/*' => Http::response('<img src="https://www.fanola.it/img/copper.png">'),
        ]);
        $product = Product::factory()->create([
            'name' => 'Fanola Color Copper Blonde 7.4', 'brand_id' => Brand::query()->firstOrCreate(['name' => 'Fanola'])->id,
            'category_id' => Category::query()->firstOrCreate(['name' => 'Hair Color'])->id,
        ]);

        $found = (new CatalogImageCandidateDiscovery(storage_path('app')))->discover($product);

        $this->assertStringContainsString('colour range, shade and package size', $found[0]['rejection_reason']);
    }

    #[Test]
    public function the_offer_audit_can_save_a_markdown_report(): void
    {
        $path = sys_get_temp_dir() . '/zz-audit-' . Str::random(5) . '.md';

        $this->artisan('offers:audit', ['--markdown' => $path])->expectsOutputToContain("Saved {$path}")->assertSuccessful();

        $this->assertStringStartsWith('# Offer price audit', (string) file_get_contents($path));
        unlink($path);
    }

    #[Test]
    public function the_photo_audit_flags_non_square_and_unreviewed_photos(): void
    {
        $brand = Brand::query()->firstOrCreate(['name' => 'Zz Audit Brand']);
        $product = Product::factory()->create(['brand_id' => $brand->id]);
        $img = imagecreatetruecolor(1600, 1000);
        File::ensureDirectoryExists(public_path('storage/images'));
        imagepng($img, public_path('storage/images/zz-wide.png'));
        $product->images()->update(['name' => 'zz-wide.png', 'variant' => 'detail', 'review_status' => 'needs_review']);
        $out = 'zz-audit-' . Str::random(4);

        $this->artisan('catalog:audit-images', ['--brand' => ['Zz Audit Brand'], '--output' => $out])->assertSuccessful();

        $flags = collect(json_decode(File::get(storage_path("app/{$out}/image_audit.json")), true)['rows'])->pluck('flags')->implode('|');
        $this->assertStringContainsString('non_square_manual_review', $flags);
        $this->assertStringContainsString('pipeline_review_pending', $flags);
        File::deleteDirectory(storage_path("app/{$out}"));
        @unlink(public_path('storage/images/zz-wide.png'));
    }

    #[Test]
    public function the_replacement_review_can_be_limited_and_handles_missing_files(): void
    {
        Http::fake(['*' => Http::response('', 404)]);
        $products = Product::factory()->count(3)->create();
        $products[0]->images()->update(['name' => 'zz-does-not-exist.png', 'variant' => 'legacy']);
        $out = 'zz-replace-' . Str::random(4);

        $this->artisan('catalog:replace-images', ['--limit' => 2, '--output' => $out, '--product' => $products->pluck('id')->all()])
            ->expectsOutputToContain('Products: 2;')
            ->assertSuccessful();
        File::deleteDirectory(storage_path("app/{$out}"));
    }

    #[Test]
    public function the_supplier_import_recreates_its_placeholder_picture(): void
    {
        $placeholder = public_path('storage/images/catalog-placeholders/pdf-product.svg');
        $backup = is_file($placeholder) ? file_get_contents($placeholder) : null;
        @unlink($placeholder);
        $csv = tempnam(sys_get_temp_dir(), 'sup') . '.csv';
        file_put_contents($csv, "code,description,retail,wholesale\nZZP-1,Placeholder test,100,80\n");

        try {
            $this->artisan('catalog:import-supplier', ['source' => $csv, '--apply' => true])->assertSuccessful();
            $this->assertFileExists($placeholder);
        } finally {
            if ($backup !== null) {
                file_put_contents($placeholder, $backup);
            }
            unlink($csv);
        }
    }
}
