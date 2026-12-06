<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\FeatureService;
use App\Services\ProductImport\ProductImporter;
use App\Services\ProductImport\SheetReader;
use App\Services\ProductImport\ValueParser;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Excel/CSV price and stock import: odd number formats, languages, files and mistakes. */
class ProductImportEdgeCasesTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        app(FeatureService::class)->update(['excel_import' => true]);
        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
    }

    private function product(array $attributes = []): Product
    {
        $product = Product::factory()->create(['price' => 500, 'stylist_price' => 300, 'quantity' => 5] + array_diff_key($attributes, ['manufacturer_code' => 1]));
        if (isset($attributes['manufacturer_code'])) {
            $product->forceFill(['manufacturer_code' => $attributes['manufacturer_code']])->save();
        }

        return $product;
    }

    private function upload(string $name, string $content)
    {
        return $this->post('/api/v1/admin/product-import', ['file' => UploadedFile::fake()->createWithContent($name, $content)], ['Accept' => 'application/json']);
    }

    private function xlsx(array $rows): string
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray($rows);
        $spreadsheet->createSheet()->setTitle('Second')->fromArray([['ID', 'Stock'], [1, 2]]);
        $path = tempnam(sys_get_temp_dir(), 'imp') . '.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }

    // ------------------------------------------------------------ values

    #[Test]
    public function numbers_in_every_local_format_are_read(): void
    {
        $this->assertSame(1380.0, ValueParser::number('1.380,00'));
        $this->assertSame(1380.0, ValueParser::number('1,380.00'));
        $this->assertSame(1380.5, ValueParser::number('1380,5'));
        $this->assertSame(1234567.0, ValueParser::number('1.234.567'));
        $this->assertSame(12.5, ValueParser::number('12.5 ден'));
        $this->assertSame(42.0, ValueParser::number(42));
        $this->assertNull(ValueParser::number(''));
        $this->assertNull(ValueParser::number(null));
        $this->assertFalse(ValueParser::number('1,2,3'));
        $this->assertFalse(ValueParser::number('abc'));
        $this->assertSame('86357', ValueParser::text(86357.0), 'an article code read as a float stays a code');
        $this->assertSame(ValueParser::key(' Маска  ТЕСТ '), ValueParser::key('маска тест'));
    }

    #[Test]
    public function visibility_is_understood_in_three_languages(): void
    {
        $all = Product::AUDIENCES;
        $this->assertNull(ValueParser::visibility(''));
        $this->assertSame($all, ValueParser::visibility('сите'));
        $this->assertSame($all, ValueParser::visibility('po'));
        $this->assertSame([], ValueParser::visibility('скриено'));
        $this->assertSame([], ValueParser::visibility('jo'));
        $this->assertSame(['customers', 'stylists'], ValueParser::visibility('салони и клиенти'));
        $this->assertSame(['guests', 'stylists'], ValueParser::visibility('Stylists, guests'));
        $this->assertSame(['guests', 'customers'], ValueParser::visibility('klientë dhe vizitorë'));
        $this->assertSame(['customers'], ValueParser::visibility('customers;;'));
        $this->assertFalse(ValueParser::visibility('guests, robots'));

        $this->assertSame('hidden', ValueParser::visibilityLabel([]));
        $this->assertSame('guests, stylists', ValueParser::visibilityLabel(['guests', 'stylists']));
    }

    // ------------------------------------------------------------- files

    #[Test]
    public function an_excel_file_is_read_with_its_sheet_names(): void
    {
        $path = $this->xlsx([['ID', 'Name', 'Stock'], [1, 'A', 3], [null, null, null], [2, 'B', 4], [null, null, null]]);

        $sheet = app(SheetReader::class)->read($path, 'xlsx');

        $this->assertSame(['Worksheet', 'Second'], $sheet['sheets']);
        $this->assertSame(['ID', 'Name', 'Stock'], $sheet['rows'][0]);
        $this->assertCount(4, $sheet['rows'], 'trailing empty rows are dropped');

        $second = app(SheetReader::class)->read($path, 'xlsx', 99);
        $this->assertSame(1, $second['sheet'], 'a sheet number past the end picks the last sheet');
        unlink($path);
    }

    #[Test]
    public function wrong_or_broken_files_are_refused_with_a_reason(): void
    {
        $this->upload('notes.pdf', "%PDF-1.4")->assertStatus(422)->assertSee('Unsupported file type');
        $this->upload('broken.xlsx', 'this is not a zip')->assertStatus(422)->assertSee('could not be read');
        $this->upload('empty.csv', "Name;Price\n")->assertStatus(422)->assertSee('no rows');
        $this->post('/api/v1/admin/product-import', [], ['Accept' => 'application/json'])->assertStatus(422);
    }

    #[Test]
    public function csv_files_with_bom_cyrillic_windows_text_and_sep_lines_are_read(): void
    {
        $reader = app(SheetReader::class);

        $bom = $reader->readCsv("\xEF\xBB\xBFName,Price\nA,1");
        $this->assertSame(['Name', 'Price'], $bom[0]);

        $cp1251 = $reader->readCsv(mb_convert_encoding("Назив;Цена\nШампон;100", 'Windows-1251', 'UTF-8'));
        $this->assertSame(['Назив', 'Цена'], $cp1251[0]);

        $sep = $reader->readCsv("sep=|\nName|Price\nA|1");
        $this->assertSame(['Name', 'Price'], $sep[0]);

        $tabs = $reader->readCsv("Name\tPrice\n\n\nA\t1\n\n");
        $this->assertSame(['Name', 'Price'], $tabs[0]);
        $this->assertSame(['A', '1'], end($tabs), 'trailing empty lines are dropped');
    }

    // ------------------------------------------------------------- plan

    #[Test]
    public function rows_are_found_by_id_and_problems_are_explained(): void
    {
        $byId = $this->product(['name' => 'Zzimp By Id']);
        $this->product(['name' => 'Zzimp Twin', 'manufacturer_code' => 'DUP-1']);
        $this->product(['name' => 'Zzimp Twin', 'manufacturer_code' => 'DUP-1']);

        $plan = (new ProductImporter())->plan([
            ['ID', 'Article code', 'Name', 'Brand', 'Category', 'Visibility', 'Stock'],
            [$byId->id, '', '', '', '', 'клиенти', 9],
            [999999999, '', '', '', '', '', 1],
            ['', 'DUP-1', '', '', '', '', 1],
            ['', '', 'Zzimp Twin', '', '', '', 1],
            [$byId->id, '', '', 'No Such Brand', 'No Such Category', 'robots', 1],
        ], null, ['update_details' => true]);

        $lines = $plan['lines'];
        $this->assertSame('id', $lines[0]['matchedBy']);
        $this->assertFalse($lines[0]['values']['visible_to_guests']);
        $this->assertTrue($lines[0]['values']['visible_to_customers']);
        $this->assertStringContainsString('No product has ID', implode(' ', $lines[1]['problems']));
        $this->assertStringContainsString('share this article code', implode(' ', $lines[2]['problems']));
        $this->assertStringContainsString('exact name', implode(' ', $lines[3]['problems']));
        $problems = implode(' ', $lines[4]['problems']);
        $this->assertStringContainsString('Brand "No Such Brand" does not exist', $problems);
        $this->assertStringContainsString('Category "No Such Category" does not exist', $problems);
        $this->assertStringContainsString('Visibility "robots" is not understood', $problems);
    }

    #[Test]
    public function a_sheet_without_an_id_code_or_name_column_is_refused(): void
    {
        $plan = (new ProductImporter())->plan([['Price', 'Stock'], [100, 2]]);

        $this->assertNotEmpty($plan['errors']);
        $this->assertStringContainsString('product ID, the article code or the name', $plan['errors'][0]);
    }

    #[Test]
    public function an_existing_brand_and_category_are_matched_by_name(): void
    {
        $product = $this->product();
        $brand = \App\Models\Brand::factory()->create(['name' => 'Zzimp Brand']);

        $untouched = (new ProductImporter())->plan([['ID', 'Brand'], [$product->id, 'zzimp  BRAND']]);
        $this->assertArrayNotHasKey('brand_id', $untouched['lines'][0]['values'], 'brands change only when asked');

        $plan = (new ProductImporter())->plan([['ID', 'Brand'], [$product->id, 'zzimp  BRAND']], null, ['update_details' => true]);

        $this->assertSame($brand->id, $plan['lines'][0]['values']['brand_id']);
        $this->assertSame(['from' => $product->brand->name, 'to' => 'zzimp BRAND'], $plan['lines'][0]['changes']['brand_id']);
    }

    // ------------------------------------------------------- apply / undo

    #[Test]
    public function preview_apply_and_undo_report_mistakes_clearly(): void
    {
        $product = $this->product(['manufacturer_code' => 'ZZ-77']);
        $token = $this->upload('s.csv', "Article code;Stock\nZZ-77;40\n")->assertOk()->json('data.token');

        $this->postJson("/api/v1/admin/product-import/{$token}/preview", ['mapping' => ['manufacturer_code' => 0, 'quantity' => 1]])->assertOk();

        $missing = (string) Str::uuid();
        $this->postJson("/api/v1/admin/product-import/{$missing}/preview")->assertStatus(422)->assertSee('expired');
        $this->postJson("/api/v1/admin/product-import/{$missing}/apply")->assertStatus(422);
        $this->postJson("/api/v1/admin/product-import/{$missing}/undo")->assertStatus(422)->assertSee('can no longer be undone');
        $this->postJson('/api/v1/admin/product-import/not-a-uuid/undo')->assertNotFound();

        $this->postJson("/api/v1/admin/product-import/{$token}/apply")->assertOk()->assertJsonPath('data.updated', 1);
        $this->assertSame(40, $product->fresh()->quantity);

        $this->postJson("/api/v1/admin/product-import/{$token}/apply")->assertOk()->assertJsonPath('data.updated', 0);
        $this->assertSame(1, Product::where('manufacturer_code', 'ZZ-77')->count(), 'applying twice changes nothing more');
    }

    #[Test]
    public function apply_is_refused_when_the_columns_cannot_find_products(): void
    {
        $token = $this->upload('s.csv', "Price;Stock\n100;2\n")->assertOk()->json('data.token');

        $this->postJson("/api/v1/admin/product-import/{$token}/apply")->assertStatus(422);
    }

    #[Test]
    public function undo_keeps_a_new_product_that_was_already_ordered(): void
    {
        $base = $this->product();
        $csv = "Article code;Name;Brand;Category;Retail price;Stock\nZZ-NEW-1;Zzimp Brand New;{$base->brand->name};{$base->category->name};120;2\n";
        $token = $this->upload('n.csv', $csv)->assertOk()->json('data.token');
        $this->postJson("/api/v1/admin/product-import/{$token}/apply", ['create_new' => true])->assertOk()->assertJsonPath('data.created', 1);
        $created = Product::where('name', 'Zzimp Brand New')->firstOrFail();
        Item::query()->insert(['order_id' => Order::factory()->create()->id, 'product_id' => $created->id, 'quantity' => 1, 'price' => 120, 'created_at' => now(), 'updated_at' => now()]);

        $this->postJson("/api/v1/admin/product-import/{$token}/undo")->assertOk()->assertJsonPath('data.kept', 1)->assertJsonPath('data.removed', 0);

        $this->assertNotNull(Product::find($created->id));
        $this->postJson("/api/v1/admin/product-import/{$token}/undo")->assertStatus(422);
    }

    #[Test]
    public function the_export_holds_every_product_and_reimports_cleanly(): void
    {
        $product = $this->product(['name' => 'Zzimp Export', 'manufacturer_code' => '0099']);
        $product->update(['visible_to_guests' => false]);

        $response = $this->get('/api/v1/admin/product-import/export')->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'exp') . '.xlsx';
        file_put_contents($path, $response->streamedContent());

        $rows = app(SheetReader::class)->read($path, 'xlsx')['rows'];
        $row = collect($rows)->first(fn ($r) => (string) $r[0] === (string) $product->id);
        $this->assertSame('0099', (string) $row[1], 'leading zeros of article codes survive');
        $this->assertSame('Zzimp Export', $row[2]);
        $this->assertSame('customers, stylists', $row[9]);

        $plan = (new ProductImporter())->plan($rows);
        $line = collect($plan['lines'])->firstWhere('productId', $product->id);
        $this->assertSame('same', $line['action'], 'an untouched export imports with no changes');
        unlink($path);
    }
}
