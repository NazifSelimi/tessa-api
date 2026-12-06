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

    // ------------------------------------------------------ hair data mapping

    private function hairTags(): array
    {
        foreach ([1 => 'Straight', 3 => 'Curly', 7 => 'Normal'] as $id => $name) {
            \Illuminate\Support\Facades\DB::table('hair_types')->updateOrInsert(['id' => $id], ['name' => $name]);
        }
        foreach ([1 => 'Dryness', 2 => 'Frizz'] as $id => $name) {
            \Illuminate\Support\Facades\DB::table('hair_concerns')->updateOrInsert(['id' => $id], ['name' => $name]);
        }
        $curly = Product::factory()->create(['name' => 'Zz Curl Cream', 'category_id' => Category::factory()->create()->id]);
        $curly->translations()->create(['locale' => \App\Support\ContentLocale::current(), 'description' => 'For curly hair, fights frizz']);
        $plain = Product::factory()->create(['name' => 'Zz Plain']);
        $plain->forceFill(['description' => ''])->save();

        return [$curly, $plain];
    }

    #[Test]
    public function hair_tags_are_only_previewed_in_a_dry_run(): void
    {
        [$curly] = $this->hairTags();

        $this->artisan('products:map-hair-data', ['--dry' => true])
            ->expectsOutputToContain('SKIP')
            ->expectsOutputToContain('DRY RUN')
            ->assertSuccessful();

        $this->assertSame(0, $curly->hairTypes()->count());
    }

    #[Test]
    public function replacing_hand_set_hair_tags_needs_a_yes(): void
    {
        [$curly] = $this->hairTags();
        $handSet = Product::factory()->create();
        $handSet->hairTypes()->attach(1);

        $this->artisan('products:map-hair-data')
            ->expectsConfirmation('This REPLACES all 1 hair-quiz tags, including tags set by hand in Admin -> Hair quiz. Continue?', 'no')
            ->expectsOutputToContain('No tags were changed')
            ->assertFailed();
        $this->assertSame(1, $handSet->hairTypes()->count());

        $this->artisan('products:map-hair-data', ['--force' => true])->expectsOutputToContain('Pivot tables populated')->assertSuccessful();
        $this->assertSame([3], $curly->hairTypes()->pluck('hair_types.id')->all());
        $this->assertContains(2, $curly->hairConcerns()->pluck('hair_concerns.id')->all());
    }

    // ------------------------------------------------ stylist invitation import

    private function invitationCsv(array $rows, ?array $headers = null): string
    {
        $path = tempnam(sys_get_temp_dir(), 'inv') . '.csv';
        $handle = fopen($path, 'w');
        fputcsv($handle, $headers ?? ['source_reference', 'display_name', 'email', 'phone', 'address', 'city', 'postal_code', 'business_name', 'business_address', 'business_city', 'business_phone']);
        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }
        fclose($handle);

        return $path;
    }

    #[Test]
    public function stylist_invitations_are_imported_skipping_known_and_unreachable_people(): void
    {
        \App\Models\User::factory()->create(['email' => 'known@example.com', 'phone' => '070 111 222']);
        $csv = $this->invitationCsv([
            ['zz-1', 'Salon One', 'one@example.com', '', 'Street 1', 'Skopje', '1000', '', '', '', ''],
            ['zz-2', 'Known Salon', 'KNOWN@example.com', '', '', '', '', '', '', '', ''],
            ['zz-3', 'Known Phone', '', '+389 70 111 222', '', '', '', '', '', '', ''],
            ['zz-4', 'No Contact', '', '', '', '', '', '', '', '', ''],
            ['zz-5', '', 'nameless@example.com', '', '', '', '', '', '', '', ''],
        ]);

        $this->artisan('stylist-invitations:import', ['path' => $csv, '--dry-run' => true])
            ->expectsOutputToContain('Eligible: 1')
            ->expectsOutputToContain('Skipped without contact: 1')
            ->expectsOutputToContain('Skipped existing account: 2')
            ->assertSuccessful();
        $this->assertSame(0, \App\Models\StylistInvitation::where('source_reference', 'zz-1')->count());

        $export = sys_get_temp_dir() . '/zz-invites-' . Str::random(6) . '/links.csv';
        $this->artisan('stylist-invitations:import', ['path' => $csv, '--activation-export' => $export])->expectsOutputToContain('Created: 1')->assertSuccessful();

        $invitation = \App\Models\StylistInvitation::where('source_reference', 'zz-1')->firstOrFail();
        $this->assertSame('Salon One', $invitation->business_name, 'the business name defaults to the display name');
        $this->assertSame('Street 1', $invitation->business_address);
        $lines = array_map('str_getcsv', file($export));
        $this->assertSame(['source_reference', 'display_name', 'activation_url', 'expires_at'], $lines[0]);
        $this->assertStringContainsString('/stylist/activate/', $lines[1][2]);
        unlink($csv);
        unlink($export);
    }

    #[Test]
    public function an_unreadable_file_or_wrong_headings_stop_the_import(): void
    {
        $this->artisan('stylist-invitations:import', ['path' => '/nope.csv'])->expectsOutputToContain('Cannot read CSV file')->assertFailed();

        $csv = $this->invitationCsv([['x']], ['name', 'email']);
        $this->artisan('stylist-invitations:import', ['path' => $csv])->expectsOutputToContain('headers do not match')->assertFailed();
        unlink($csv);
    }

    // ------------------------------------------------- supplier price list

    private function supplierCsv(string $body): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sup') . '.csv';
        file_put_contents($path, $body);

        return $path;
    }

    #[Test]
    public function the_supplier_list_is_previewed_then_imported_without_touching_existing_products(): void
    {
        $existing = Product::factory()->create(['name' => 'Zz Kept Name', 'price' => 999]);
        $existing->forceFill(['manufacturer_code' => 'ZZS-1'])->save();
        $csv = $this->supplierCsv(implode("\n", [
            'Code,Description,Retail,Wholesale',
            'ZZS-1,Нешто друго,100,80',
            'ZZS-2,Fanola No Yellow Shampoo 350ml,"1,350",900',
            'ZZS-3,RR Real Star Маска 500ml,1200,',
            'ZZS-4,,500,400',
            'ZZS-5,Nothing,abc,1',
            'ZZS-6,Too,many,columns,here',
        ]) . "\n");

        $this->artisan('catalog:import-supplier', ['source' => $csv])
            ->expectsOutputToContain('Dry run only')
            ->assertSuccessful();
        $this->assertNull(Product::where('manufacturer_code', 'ZZS-2')->first());

        $this->artisan('catalog:import-supplier', ['source' => $csv, '--apply' => true, '--batch' => 'zz-batch'])
            ->expectsOutputToContain('Existing products were not altered')
            ->assertSuccessful();

        $this->assertSame('Zz Kept Name', $existing->fresh()->name);
        $shampoo = Product::where('manufacturer_code', 'ZZS-2')->firstOrFail();
        $this->assertSame('Fanola', $shampoo->brand->name);
        $this->assertSame('Shampoo', $shampoo->category->name);
        $this->assertEquals(1350, $shampoo->price);
        $this->assertSame(0, (int) $shampoo->quantity);
        $this->assertSame('zz-batch', $shampoo->images()->first()->metadata['import_batch']);

        $mask = Product::where('manufacturer_code', 'ZZS-3')->firstOrFail();
        $this->assertSame('RR Real Star Maska 500ml', $mask->name, 'Cyrillic becomes Latin');
        $this->assertSame('Rr Line', $mask->brand->name);
        $this->assertEquals(1200, $mask->stylist_price, 'no wholesale price: the retail price is kept');
        $this->assertTrue($mask->images()->first()->metadata['wholesale_missing']);
        $this->assertNull(Product::where('manufacturer_code', 'ZZS-4')->first());
        $this->assertNull(Product::where('manufacturer_code', 'ZZS-5')->first());
        unlink($csv);
    }

    #[Test]
    public function imported_names_can_be_refreshed_but_hand_made_products_are_never_renamed(): void
    {
        $first = $this->supplierCsv("code,description,retail,wholesale\nZZR-1,Шампон 250ml,300,200\n");
        $this->artisan('catalog:import-supplier', ['source' => $first, '--apply' => true])->assertSuccessful();
        $manual = Product::factory()->create(['name' => 'Zz Manual']);
        $manual->forceFill(['manufacturer_code' => 'ZZR-2'])->save();

        $second = $this->supplierCsv("code,description,retail,wholesale\nZZR-1,Fanola Shampoo 250ml,300,200\nZZR-2,Renamed by supplier,300,200\n");
        $this->artisan('catalog:import-supplier', ['source' => $second, '--apply' => true, '--refresh-imported' => true])->assertSuccessful();

        $this->assertSame('Fanola Shampoo 250ml', Product::where('manufacturer_code', 'ZZR-1')->firstOrFail()->name);
        $this->assertSame('Zz Manual', $manual->fresh()->name);
        unlink($first);
        unlink($second);
    }

    #[Test]
    public function product_groups_are_guessed_from_the_name(): void
    {
        $names = [
            'Fanola Color 6.0 farba' => 'Hair Color', 'Oksidant 20 vol' => 'Activator', 'Blansh Powder' => 'Bleach and De Color',
            'Lak Strong Spray' => 'Styling', 'Shampoo Tester' => 'Shampoo', 'Parfem Tester' => 'Tester', 'Balsam Soft' => 'Conditioner',
            'Ampul Lotion' => 'Lotion', 'Filler Pro' => 'Filler', 'Shine Fluid' => 'Fluid', 'Komplet Gift' => 'Sets', 'Unknown Thing' => \App\Services\CategoryService::REVIEW_CATEGORY,
        ];
        $lines = ['code,description,retail,wholesale'];
        $i = 0;
        foreach (array_keys($names) as $name) {
            $lines[] = 'ZZG-' . (++$i) . ",{$name},100,80";
        }
        $csv = $this->supplierCsv(implode("\n", $lines) . "\n");

        $this->artisan('catalog:import-supplier', ['source' => $csv, '--apply' => true])->assertSuccessful();

        $i = 0;
        foreach ($names as $name => $category) {
            $this->assertSame($category, Product::where('manufacturer_code', 'ZZG-' . (++$i))->firstOrFail()->category->name, $name);
        }
        $this->assertSame('Supplier catalogue', Product::where('manufacturer_code', 'ZZG-12')->firstOrFail()->brand->name);
        unlink($csv);
    }

    #[Test]
    public function a_missing_or_malformed_supplier_file_is_refused(): void
    {
        $this->artisan('catalog:import-supplier', ['source' => '/nope.csv'])->expectsOutputToContain('CSV not found')->assertFailed();

        $empty = $this->supplierCsv('');
        try {
            $this->artisan('catalog:import-supplier', ['source' => $empty])->run();
            $this->fail('an empty CSV must stop the import');
        } catch (\RuntimeException $e) {
            $this->assertSame('CSV is empty.', $e->getMessage());
        }

        $noPrice = $this->supplierCsv("code,description,retail\nA,B,1\n");
        try {
            $this->artisan('catalog:import-supplier', ['source' => $noPrice])->run();
            $this->fail('a CSV without the wholesale column must stop the import');
        } catch (\RuntimeException $e) {
            $this->assertSame('CSV must include wholesale.', $e->getMessage());
        }
        unlink($empty);
        unlink($noPrice);
    }
}
