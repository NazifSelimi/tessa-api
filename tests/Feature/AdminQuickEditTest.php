<?php

namespace Tests\Feature;

use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Admin -> Quick edit: every product next to the price list, saved at once, each change undoable. */
class AdminQuickEditTest extends TestCase
{
    use DatabaseTransactions;

    private function admin(): string
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN])->createToken('t')->plainTextToken;
    }

    private function product(string $code): Product
    {
        $product = Product::factory()->create(['quantity' => 10, 'price' => 1000, 'stylist_price' => 600]);
        $product->forceFill(['manufacturer_code' => $code])->save();

        return $product->fresh();
    }

    #[Test]
    public function only_admins_can_open_it(): void
    {
        $token = User::factory()->create(['role' => User::ROLE_USER])->createToken('t')->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/admin/quick-edit')->assertForbidden();
    }

    #[Test]
    public function the_uploaded_list_is_matched_by_code(): void
    {
        $product = $this->product('QE-1076573');
        $csv = "Ц Е Н О В Н И К,,,,,\nТеса Консалт,,,,,\nШифра,Опис,единична мерка,Бренд,Малопродажна цена,Големопродажна цена\nQE-1076573,CLEAR OIL 500 ML,бр.,,1650,1299\nQE-NEW,Not in shop,бр.,,100,50\n";
        $file = UploadedFile::fake()->createWithContent('Cenovnik.csv', $csv);
        $admin = $this->admin();

        $this->withToken($admin)->post('/api/v1/admin/quick-edit/price-list', ['file' => $file])->assertOk()->assertJsonPath('data.rows', 2);

        $data = $this->withToken($admin)->getJson('/api/v1/admin/quick-edit')->assertOk()->json('data');
        $row = collect($data['products'])->firstWhere('id', $product->id);
        $this->assertSame(1650.0, $row['list']['retail']);
        $this->assertSame(1299.0, $row['list']['salon']);
        $this->assertContains('QE-NEW', collect($data['unmatched'])->pluck('code'));
    }

    #[Test]
    public function a_change_saves_at_once_and_can_be_undone(): void
    {
        $product = $this->product('QE-2');
        $admin = $this->admin();

        $this->withToken($admin)->patchJson("/api/v1/admin/quick-edit/products/{$product->id}", ['price' => 935, 'stylist_price' => 690, 'quantity' => 25])
            ->assertOk()->assertJsonPath('data.price', 935)->assertJsonPath('data.stock', 25);
        $this->assertSame(935.0, (float) $product->fresh()->price);

        // An order takes 3 pieces before the undo: those stay taken.
        $product->fresh()->forceFill(['quantity' => 22])->save();

        $this->withToken($admin)->postJson("/api/v1/admin/quick-edit/products/{$product->id}/undo")->assertOk();
        $fresh = $product->fresh();
        $this->assertSame(1000.0, (float) $fresh->price);
        $this->assertSame(600.0, (float) $fresh->stylist_price);
        $this->assertSame(7, $fresh->quantity);

        $this->withToken($admin)->postJson("/api/v1/admin/quick-edit/products/{$product->id}/undo")->assertStatus(422);
    }

    #[Test]
    public function hiding_and_showing_again_keeps_who_could_see_it(): void
    {
        $product = $this->product('QE-3');
        $product->setVisibleTo(['stylists'])->save();
        $admin = $this->admin();

        $this->withToken($admin)->patchJson("/api/v1/admin/quick-edit/products/{$product->id}", ['visible' => false])->assertOk()->assertJsonPath('data.visible', false);
        $this->assertSame([], $product->fresh()->visibleTo());

        $this->withToken($admin)->patchJson("/api/v1/admin/quick-edit/products/{$product->id}", ['visible' => true])->assertOk()->assertJsonPath('data.visible', true);
        $this->assertSame(['stylists'], $product->fresh()->visibleTo());
    }

    #[Test]
    public function a_list_row_can_be_paired_by_hand_or_marked_not_on_site(): void
    {
        $product = $this->product('QE-4');
        $item = PriceListItem::create(['code' => 'OTHER', 'name' => 'Other name', 'retail_price' => 500, 'salon_price' => 300]);
        $admin = $this->admin();

        $this->withToken($admin)->patchJson("/api/v1/admin/quick-edit/price-list/{$item->id}", ['product_id' => $product->id])->assertOk();
        $row = collect($this->withToken($admin)->getJson('/api/v1/admin/quick-edit')->json('data.products'))->firstWhere('id', $product->id);
        $this->assertSame($item->id, $row['list']['id']);

        $this->withToken($admin)->patchJson("/api/v1/admin/quick-edit/price-list/{$item->id}", ['product_id' => null, 'status' => 'not_on_site'])->assertOk()->assertJsonPath('data.status', 'not_on_site');
    }
}
