<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Bundle;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductFamily;
use App\Models\User;
use App\Services\AdminQuery\AdminQueryService;
use App\Services\Documents\PriceListData;
use App\Services\FeatureService;
use App\Services\Mail\DeliverabilityCheck;
use App\Services\ProductImport\ColumnMapper;
use App\Services\ProductImport\SheetReader;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Price list colour lines, product problem details, column dates, xls files and more. */
class TailBatchThreeTest extends TestCase
{
    use DatabaseTransactions;

    private function asAdmin()
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken(User::factory()->create(['role' => User::ROLE_ADMIN])->createToken('t')->plainTextToken);
    }

    #[Test]
    public function a_colour_line_prints_once_with_its_lowest_price_and_shade_count(): void
    {
        $brand = Brand::factory()->create(['name' => 'Zzpl Brand']);
        $category = Category::factory()->create(['name' => 'Zzpl Colour']);
        $family = ProductFamily::query()->create(['name' => 'Zzpl Colour Line', 'slug' => 'zzpl-' . Str::random(4), 'brand_id' => $brand->id, 'category_id' => $category->id]);
        foreach ([[500, '6.0'], [450, '7.0'], [500, '8.0']] as [$price, $shade]) {
            Product::factory()->create(['name' => "Zzpl {$shade}", 'price' => $price, 'brand_id' => $brand->id, 'category_id' => $category->id, 'product_family_id' => $family->id, 'quantity' => 3]);
        }

        $data = PriceListData::build(['audience' => 'customers', 'brand_ids' => [$brand->id]], 'mk');

        $rows = $data['groups'][0]['categories'][0]['rows'];
        $this->assertCount(1, $rows, 'one row for the whole colour line');
        $row = $rows[0];
        $this->assertSame('Zzpl Colour Line', $row['name']);
        $this->assertNotNull($row, json_encode($data));
        $this->assertEquals(450, $row['price']);
        $this->assertSame(3, $row['shades']);
        $this->assertTrue($row['from'], 'prices differ, so the list says "from"');
    }

    #[Test]
    public function the_problem_list_explains_brand_category_tester_and_auto_photo_issues(): void
    {
        $review = Product::factory()->create([
            'name' => 'Zzprob2 Shampoo Tester 1kg', 'brand_id' => Brand::query()->firstOrCreate(['name' => 'Supplier catalogue'])->id,
            'category_id' => Category::query()->firstOrCreate(['name' => 'Catalogue review'])->id,
        ]);
        $tester = Product::factory()->create(['name' => 'Zzprob2 Mask Tester 500gr', 'category_id' => Category::query()->firstOrCreate(['name' => 'Shampoo'])->id]);
        $tester->images()->update(['metadata' => ['catalog_audit_source' => 'fanola.it']]);

        $rows = collect($this->asAdmin()->getJson('/api/v1/admin/products/problems')->assertOk()->json('products'))->keyBy('id');

        $this->assertContains('no_brand', $rows[$review->id]['codes']);
        $this->assertContains('no_category', $rows[$review->id]['codes']);
        $this->assertContains('auto_photo_only', $rows[$tester->id]['codes']);
    }

    #[Test]
    public function the_newest_dated_column_wins_and_stock_movement_columns_are_ignored(): void
    {
        $mapping = ColumnMapper::suggest(['Шифра', 'Назив', 'Залиха 01.11.2026', 'Залиха 2026-12-05', 'Влезна залиха', 'Цена']);

        $this->assertSame(3, $mapping['quantity'], 'the latest dated stock column');
    }

    #[Test]
    public function an_old_excel_97_file_is_read(): void
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray([['Code', 'Price'], ['A1', 120]]);
        $path = tempnam(sys_get_temp_dir(), 'xls') . '.xls';
        (new Xls($spreadsheet))->save($path);

        $sheet = app(SheetReader::class)->read($path, 'xls');
        unlink($path);

        $this->assertSame(['Code', 'Price'], $sheet['rows'][0]);
    }

    #[Test]
    public function a_csv_delimiter_is_detected_from_the_first_lines(): void
    {
        $rows = app(SheetReader::class)->readCsv(implode("\n", array_merge(['a;b;c'], array_fill(0, 30, '1;2;3'))));

        $this->assertSame(['a', 'b', 'c'], $rows[0]);
        $this->assertCount(31, $rows);
    }

    #[Test]
    public function number_fields_can_be_checked_for_empty(): void
    {
        $brand = Brand::factory()->create();
        $withCost = Product::factory()->create(['brand_id' => $brand->id, 'cost_price' => 100]);
        $noCost = Product::factory()->create(['brand_id' => $brand->id, 'cost_price' => null]);
        $ids = fn (string $op) => app(AdminQueryService::class)->build('products', ['logic' => 'and', 'conditions' => [
            ['field' => 'brand_id', 'op' => 'in', 'value' => [$brand->id]], ['field' => 'cost_price', 'op' => $op],
        ]])->pluck('products.id')->all();

        $this->assertSame([$noCost->id], $ids('empty'));
        $this->assertSame([$withCost->id], $ids('not_empty'));
    }

    #[Test]
    public function an_offer_update_can_change_its_products(): void
    {
        app(FeatureService::class)->update(['bundles' => true]);
        $bundle = Bundle::create(['name' => 'Zz Upd', 'is_active' => false, 'is_dynamic' => false, 'audience' => 'all', 'promotion_type' => 'percentage', 'discount_percentage' => 10]);
        $a = Product::factory()->create();
        $b = Product::factory()->create();

        $this->asAdmin()->putJson("/api/v1/admin/bundles/{$bundle->id}", ['products' => [['product_id' => $a->id, 'quantity' => 2], ['product_id' => $b->id, 'quantity' => 1]]])
            ->assertOk();

        $this->assertSame([$a->id, $b->id], $bundle->products()->orderBy('products.id')->pluck('products.id')->all());
    }

    #[Test]
    public function a_photo_without_review_marks_counts_as_legacy(): void
    {
        app(FeatureService::class)->update(['image_review' => true]);
        $legacy = Product::factory()->create(['name' => 'Zzlegacy Photo']);

        $row = collect($this->asAdmin()->getJson('/api/v1/admin/catalog-image-health?search=Zzlegacy')->assertOk()->json('products'))->first();

        $this->assertSame((string) $legacy->id, $row['id']);
        $this->assertSame('legacy', $row['status']);
    }

    #[Test]
    public function a_real_dns_lookup_answers_with_a_list(): void
    {
        $method = new \ReflectionMethod(DeliverabilityCheck::class, 'records');

        $this->assertIsArray($method->invoke(new DeliverabilityCheck(), 'localhost', DNS_TXT));
    }
}
