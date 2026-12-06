<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The read-only photo audit scripts: they write review files and never change
 * a product photo. A fake manufacturer site stands in for fanola.it.
 */
class CatalogImageScriptsTest extends TestCase
{
    use DatabaseTransactions;

    private string $out = 'zz-test-audits';

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/' . $this->out));
        @unlink(public_path('storage/images/zz-shared-legacy.png'));
        parent::tearDown();
    }

    private function png(int $size, bool $alpha = false): string
    {
        $img = imagecreatetruecolor($size, $size);
        imagesavealpha($img, true);
        imagealphablending($img, false);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 255, 255, 255, $alpha ? 100 : 0));
        ob_start();
        imagepng($img);

        return ob_get_clean();
    }

    private function fakeManufacturer(): void
    {
        $base = 'https://www.fanola.it';
        $page = fn (string $img) => "<html><head><meta property=\"og:image\" content=\"{$img}\"></head><body><img src=\"/img/logo.png\"></body></html>";
        Http::fake([
            "{$base}/sitemap.xml" => Http::response('<urlset>' . collect([
                'no-yellow-shampoo', 'botugen-mask', 'vitamins-spray', 'wonder-fluid', 'nutri-care-tiny', 'fiber-fix-lotion', 'smooth-care-text', 'oro-therapy-gold-oil',
            ])->map(fn ($p) => "<url><loc>{$base}/en/product/{$p}/</loc></url>")->implode('') . "<url><loc>{$base}/en/blog/news/</loc></url><url><loc>https://other.example/product/x</loc></url></urlset>"),
            "{$base}/en/product/no-yellow-shampoo/" => Http::response($page("{$base}/img/no-yellow-shampoo.png")),
            "{$base}/en/product/botugen-mask/" => Http::response('<img src="/img/botugen.webp?v=2"><source srcset="//cdn.fanola.it/b-1.jpg 1x, //cdn.fanola.it/b-2.jpg 2x">'),
            "{$base}/en/product/vitamins-spray/" => Http::response('', 500),
            "{$base}/en/product/wonder-fluid/" => Http::response('<html><body>No pictures here</body></html>'),
            "{$base}/en/product/nutri-care-tiny/" => Http::response($page("{$base}/img/tiny.jpg")),
            "{$base}/en/product/fiber-fix-lotion/" => Http::response($page("{$base}/img/missing.png")),
            "{$base}/en/product/smooth-care-text/" => Http::response($page("{$base}/img/text.png")),
            "{$base}/en/product/oro-therapy-gold-oil/" => Http::response($page("{$base}/img/oro.png")),
            "{$base}/img/no-yellow-shampoo.png" => Http::response($this->png(1200), 200, ['Content-Type' => 'image/png']),
            "{$base}/img/botugen.webp*" => Http::response($this->png(1100), 200, ['Content-Type' => 'image/webp']),
            "{$base}/img/tiny.jpg" => Http::response($this->png(50), 200, ['Content-Type' => 'image/jpeg']),
            "{$base}/img/missing.png" => Http::response('', 404),
            "{$base}/img/text.png" => Http::response('just text', 200, ['Content-Type' => 'text/plain']),
            "{$base}/img/oro.png" => Http::response($this->png(1200, true), 200, ['Content-Type' => 'application/octet-stream']),
        ]);
    }

    private function product(string $name, string $brand = 'Fanola', string $category = 'Shampoo'): Product
    {
        return Product::factory()->create([
            'name' => $name,
            'brand_id' => Brand::query()->firstOrCreate(['name' => $brand])->id,
            'category_id' => Category::query()->firstOrCreate(['name' => $category])->id,
        ]);
    }

    #[Test]
    public function installing_candidate_photos_is_always_refused(): void
    {
        $this->artisan('catalog:replace-images', ['--install-probable' => true])->expectsOutputToContain('Refusing to install')->assertFailed();
    }

    #[Test]
    public function the_replacement_review_covers_every_case_and_changes_nothing(): void
    {
        $this->fakeManufacturer();
        $products = [
            'good' => $this->product('Fanola No Yellow Shampoo 350ml'),
            'botugen' => $this->product('Fanola Botugen Mask'),
            'botugen2' => $this->product('Fanola Botugen Mask Big'),
            'shade' => $this->product('Fanola 6.0', 'Fanola', 'Hair Color'),
            'down' => $this->product('Fanola Vitamins Spray'),
            'noimg' => $this->product('Fanola Wonder Fluid'),
            'tiny' => $this->product('Fanola Nutri Care Tiny'),
            'gone' => $this->product('Fanola Fiber Fix Lotion'),
            'text' => $this->product('Fanola Smooth Care Text'),
            'alpha' => $this->product('Fanola Oro Therapy Gold Oil', 'Oro Therapy'),
            'nomatch' => $this->product('Fanola Zzzqqq Unmatchable'),
            'other' => $this->product('Some Brand Shampoo', 'Zz Unknown Brand'),
        ];
        File::ensureDirectoryExists(public_path('storage/images'));
        File::put(public_path('storage/images/zz-shared-legacy.png'), $this->png(10));
        foreach (['good', 'down'] as $key) {
            $products[$key]->images()->update(['name' => 'zz-shared-legacy.png', 'variant' => 'legacy']);
        }
        $photosBefore = \App\Models\Image::query()->whereIn('product_id', collect($products)->pluck('id'))->pluck('name', 'id')->all();

        $args = ['--output' => $this->out . '/replace', '--approved-only' => true];
        foreach ($products as $p) {
            $args['--product'][] = $p->id;
        }
        $this->artisan('catalog:replace-images', $args)
            ->expectsOutputToContain('No images were installed')
            ->expectsOutputToContain('candidate installations: 0; existing image changes: 0; database changes: 0')
            ->assertSuccessful();

        $dir = storage_path('app/' . $this->out . '/replace');
        foreach (['image_replacement_manifest.csv', 'catalog_image_coverage.csv', 'catalog_image_coverage_summary.json', 'image_replacement_manifest.json', 'image_validation.csv', 'image_replacement_backup.csv', 'image_conflicts.csv', 'README.md'] as $file) {
            $this->assertFileExists("$dir/$file");
        }
        $rows = collect(json_decode(File::get("$dir/image_replacement_manifest.json"), true)['rows'])->groupBy('product_id');
        $row = fn (string $key) => $rows[$products[$key]->id][0];

        $this->assertNotNull($row('good')['downloaded_path']);
        $this->assertSame('white', $row('good')['background_type']);
        $this->assertSame('conflict', $row('botugen')['replacement_status'], 'one source for two products');
        $this->assertSame('conflict', $row('botugen2')['replacement_status']);
        $this->assertSame('ambiguous', $row('shade')['match_confidence']);
        $this->assertStringContainsString('could not be read', $row('down')['rejection_reason']);
        $this->assertStringContainsString('No image URL', $row('noimg')['rejection_reason']);
        $this->assertSame('low_resolution', $row('tiny')['visual_quality']);
        $this->assertNull($row('gone')['downloaded_path']);
        $this->assertNull($row('text')['downloaded_path']);
        $this->assertTrue((bool) $row('alpha')['has_alpha']);
        $this->assertNull($row('nomatch')['source_image_url']);
        $this->assertNull($row('other')['source_image_url']);

        $summary = json_decode(File::get("$dir/catalog_image_coverage_summary.json"), true);
        $this->assertSame(12, $summary['total_products']);
        $this->assertGreaterThanOrEqual(1, $summary['conflict']);
        $this->assertStringContainsString('Rate-limit/access failures: 1', File::get("$dir/README.md"), 'the unreadable page is counted');
        $this->assertStringContainsString('zz-shared-legacy.png', File::get("$dir/image_conflicts.csv"), 'a photo shared by two products is flagged');

        $this->assertSame($photosBefore, \App\Models\Image::query()->whereIn('product_id', collect($products)->pluck('id'))->pluck('name', 'id')->all());
    }

    #[Test]
    public function the_photo_audit_lists_each_photo_and_flags_shared_ones(): void
    {
        $a = $this->product('Fanola Audit A');
        $b = $this->product('Fanola Audit B');
        $none = $this->product('Fanola Audit No Photo');
        $none->images()->delete();
        $this->product('Other Brand Thing', 'Zz Not Audited');
        File::ensureDirectoryExists(public_path('storage/images'));
        File::put(public_path('storage/images/zz-shared-legacy.png'), $this->png(20));
        $a->images()->update(['name' => 'zz-shared-legacy.png']);
        $b->images()->update(['name' => 'zz-shared-legacy.png']);
        $a->images()->create(['name' => 'https://cdn.example/remote.jpg', 'url' => 'https://cdn.example/remote.jpg', 'variant' => 'detail']);

        $this->artisan('catalog:audit-images', ['--brand' => ['Fanola'], '--output' => $this->out . '/audit'])
            ->expectsOutputToContain('missing-image products: 1')
            ->assertSuccessful();

        $json = json_decode(File::get(storage_path('app/' . $this->out . '/audit/image_audit.json')), true);
        $this->assertSame(['Fanola'], $json['brands']);
        $rows = collect($json['rows']);
        $this->assertFalse($rows->contains('product_name', 'Other Brand Thing'));
        $shared = $rows->where('product_id', $a->id)->firstWhere('image_reference', 'zz-shared-legacy.png');
        $this->assertStringContainsString('shared_image_manual_review', $shared['flags']);
        $this->assertNotEmpty($shared['sha256']);
        $this->assertFileExists(storage_path('app/' . $this->out . '/audit/image_audit.csv'));

        $this->artisan('catalog:audit-images', ['--brand' => ['Nobody At All'], '--output' => $this->out . '/empty'])->assertSuccessful();
        $this->assertFileExists(storage_path('app/' . $this->out . '/empty/image_sources.csv'));
    }
}
