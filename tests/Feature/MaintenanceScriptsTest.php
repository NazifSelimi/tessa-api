<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\HairConcern;
use App\Models\Image;
use App\Models\Product;
use App\Support\ProductCatalogGuidance;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The admin's command-line maintenance scripts: dry runs change nothing, real runs do what they say. */
class MaintenanceScriptsTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function hair_colour_categories_are_listed_ticked_or_found_by_name(): void
    {
        Category::factory()->create(['name' => 'Zz Hair Color']);

        $this->artisan('categories:hair-colour')->expectsOutputToContain('The name search finds')->assertSuccessful();

        Category::factory()->create(['name' => 'Zz Ticked Colours', 'is_hair_colour' => true]);
        $this->artisan('categories:hair-colour')->expectsOutputToContain('Categories ticked as hair colour')->assertSuccessful();
    }

    #[Test]
    public function a_price_list_is_loaded_from_a_file_or_the_missing_file_is_named(): void
    {
        $this->artisan('price-list:import', ['file' => '/nope/list.csv'])->expectsOutputToContain('No file at /nope/list.csv')->assertFailed();

        $path = tempnam(sys_get_temp_dir(), 'pl') . '.csv';
        file_put_contents($path, "Шифра;Опис;Малопродажна;Големопродажна\nZZ-1;Шампон;1.200,00;900\nZZ-2;Маска;800;600\n");

        $this->artisan('price-list:import', ['file' => $path, '--name' => 'Zz list'])->expectsOutputToContain('2 price list rows loaded')->assertSuccessful();
        unlink($path);
    }

    #[Test]
    public function uploaded_photos_get_web_copies_except_unreadable_ones(): void
    {
        Storage::fake('public');
        $img = imagecreatetruecolor(1500, 900);
        ob_start();
        imagepng($img);
        Storage::disk('public')->put('images/admin-review/zz-good.png', ob_get_clean());
        Storage::disk('public')->put('images/admin-review/zz-bad.png', 'not an image');
        $product = Product::factory()->create();
        $good = $product->images()->create(['name' => 'admin-review/zz-good.png', 'variant' => 'detail']);
        $bad = $product->images()->create(['name' => 'admin-review/zz-bad.png', 'variant' => 'detail']);

        $this->artisan('images:optimize-uploads', ['--dry-run' => true])->expectsOutputToContain('2 uploaded photo(s)')->assertSuccessful();
        $this->assertSame('admin-review/zz-good.png', $good->fresh()->name);

        $this->artisan('images:optimize-uploads')
            ->expectsOutputToContain("Skipped image {$bad->id}")
            ->expectsOutputToContain('Made 1 web copies')
            ->assertSuccessful();

        $this->assertStringEndsWith('.webp', $good->fresh()->name);
        $this->assertSame('admin-review/zz-good.png', $good->fresh()->metadata['original_upload']);
        $this->assertSame('admin-review/zz-bad.png', $bad->fresh()->name);
    }

    #[Test]
    public function technical_products_are_marked_salon_only(): void
    {
        $tech = Product::factory()->create(['name' => 'Zz Oxy 20 vol', 'stylist_only' => false, 'category_id' => Category::factory()->create(['name' => 'Hydrogen Peroxide'])->id]);
        $shampoo = Product::factory()->create(['name' => 'Zz Daily Shampoo', 'stylist_only' => true, 'category_id' => Category::factory()->create(['name' => 'Shampoo'])->id]);

        $this->artisan('products:classify-catalog', ['--dry' => true])->expectsOutputToContain('Would update')->assertSuccessful();
        $this->assertFalse((bool) $tech->fresh()->stylist_only);

        $this->artisan('products:classify-catalog')->expectsOutputToContain("#{$tech->id} Zz Oxy 20 vol: stylist_only false -> true")->assertSuccessful();
        $this->assertTrue((bool) $tech->fresh()->stylist_only);
        $this->assertFalse((bool) $shampoo->fresh()->stylist_only);
    }

    #[Test]
    public function the_catalogue_guidance_knows_each_system_and_routine_role(): void
    {
        $activator = ProductCatalogGuidance::forProduct('Activator', 'Oro Therapy Activator');
        $this->assertSame(['Oro Therapy Color Keratin'], $activator['compatibleWith']);
        $this->assertSame(['No Yellow Color system'], ProductCatalogGuidance::forProduct('Activator', 'No Yellow Activator')['compatibleWith']);
        $this->assertSame(['Fanola Color system'], ProductCatalogGuidance::forProduct('Activator', 'Developer')['compatibleWith']);
        $this->assertSame([], ProductCatalogGuidance::forProduct('Hydrogen Peroxide', 'Oro Puro Oxy')['compatibleWith']);
        $this->assertContains('Color Zoom', ProductCatalogGuidance::forProduct('Hydrogen Peroxide', 'Oxy 30')['compatibleWith']);
        $this->assertSame(['Oro Therapy Gold Activator'], ProductCatalogGuidance::forProduct('Hair Color', 'Oro Therapy 6.0')['compatibleWith']);
        $this->assertStringContainsString('Gold system', implode(' ', ProductCatalogGuidance::forProduct('Hair Color', 'Orotherapy 7.1')['professionalGuidance']['notes']));

        $role = fn (string $category, string $name) => ProductCatalogGuidance::forProduct($category, $name)['consumerRoutineRole'];
        $this->assertSame('protect', $role('Spray', 'Heat Protect Spray'));
        $this->assertSame('smooth', $role('Fluid', 'Smoothing Fluid'));
        $this->assertSame('repair', $role('Mask', 'Repair Mask'));
        $this->assertSame('cleanse', $role('Shampoo', 'Daily Shampoo'));
        $this->assertSame('nourish', $role('Conditioner', 'Daily Conditioner'));
        $this->assertSame('repair', $role('Lotion', 'Scalp Lotion'));
        $this->assertNull($role('Brushes', 'Round Brush'));
    }

    #[Test]
    public function the_hair_quiz_catalogue_is_applied_or_previewed(): void
    {
        $catalogue = json_decode((string) file_get_contents(database_path('data/hair-quiz-catalogue.json')), true);
        [$id, $entry] = [array_key_first($catalogue['products']), reset($catalogue['products'])];
        $hiddenId = array_key_first($catalogue['hidden'] ?? []);
        foreach (array_filter([$id, $hiddenId]) as $productId) {
            Product::query()->whereKey($productId)->exists() || Product::factory()->create()->forceFill(['id' => (int) $productId])->save();
        }
        foreach ($entry['needs'] as $slug) {
            HairConcern::query()->where('slug', $slug)->exists() || HairConcern::query()->forceCreate(['name' => 'Zz ' . $slug . Str::random(3), 'slug' => $slug]);
        }
        foreach ($entry['types'] as $slug) {
            \App\Models\HairType::query()->where('slug', $slug)->exists() || \App\Models\HairType::query()->forceCreate(['name' => 'Zz ' . $slug . Str::random(3), 'slug' => $slug]);
        }
        foreach ($catalogue['products'] as $otherId => $other) {
            foreach (array_merge($other['needs'], []) as $slug) {
                HairConcern::query()->where('slug', $slug)->exists() || HairConcern::query()->forceCreate(['name' => 'Zz ' . $slug . Str::random(3), 'slug' => $slug]);
            }
            foreach ($other['types'] as $slug) {
                \App\Models\HairType::query()->where('slug', $slug)->exists() || \App\Models\HairType::query()->forceCreate(['name' => 'Zz ' . $slug . Str::random(3), 'slug' => $slug]);
            }
        }

        $this->artisan('quiz:apply-catalogue', ['--dry-run' => true])->expectsOutputToContain('Would update')->assertSuccessful();
        $this->assertNotSame($entry['step'], Product::findOrFail((int) $id)->quiz_step);

        $this->artisan('quiz:apply-catalogue')->expectsOutputToContain('Updated')->expectsOutputToContain('Not found (skipped)')->assertSuccessful();
        $this->assertSame($entry['step'], Product::findOrFail((int) $id)->quiz_step);
        $this->assertSame(count($entry['needs']), Product::findOrFail((int) $id)->hairConcerns()->count());
        if ($hiddenId) {
            $this->assertSame('hidden', Product::findOrFail((int) $hiddenId)->quiz_mode);
        }
    }
}
