<?php

namespace Tests\Feature;

use App\Models\HairConcern;
use App\Models\HairType;
use App\Models\Product;
use App\Models\User;
use App\Services\FeatureService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Admin → Hair quiz: which products the quiz may show, their tags, and a preview. */
class HairQuizAdminTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        app(FeatureService::class)->update(['hair_quiz' => true]);
        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function asAdmin()
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->admin->createToken('t')->plainTextToken);
    }

    private function names(string $query): array
    {
        return array_column($this->asAdmin()->getJson('/api/v1/admin/hair-quiz/products?per_page=100&search=Zzq&' . $query)->assertOk()->json('data'), 'name');
    }

    #[Test]
    public function the_list_filters_by_mode_tags_stock_and_step(): void
    {
        $type = HairType::factory()->create();
        $featured = Product::factory()->create(['name' => 'Zzq Featured Shampoo', 'quiz_mode' => 'featured', 'quiz_step' => 'shampoo', 'quantity' => 5]);
        $featured->hairTypes()->attach($type->id);
        Product::factory()->create(['name' => 'Zzq Hidden Mask', 'quiz_mode' => 'hidden', 'quiz_step' => 'mask', 'quantity' => 0]);
        Product::factory()->create(['name' => 'Zzq Plain Thing', 'quiz_mode' => 'auto', 'quiz_step' => null, 'quantity' => 3]);

        $this->assertSame(['Zzq Featured Shampoo', 'Zzq Plain Thing', 'Zzq Hidden Mask'], $this->names(''), 'featured first, hidden last');
        $this->assertSame(['Zzq Hidden Mask'], $this->names('mode=hidden'));
        $this->assertSame(['Zzq Featured Shampoo'], $this->names('tagged=yes'));
        $this->assertNotContains('Zzq Featured Shampoo', $this->names('tagged=no'));
        $this->assertSame(['Zzq Hidden Mask'], $this->names('stock=out'));
        $this->assertNotContains('Zzq Hidden Mask', $this->names('stock=in'));
        $this->assertSame(['Zzq Featured Shampoo'], $this->names('step=shampoo'));
        $this->assertSame(['Zzq Plain Thing'], $this->names('step=none'));

        $row = $this->asAdmin()->getJson('/api/v1/admin/hair-quiz/products?search=Zzq Featured')->json('data.0');
        $this->assertSame([(int) $type->id], $row['hairTypeIds']);
        $this->assertNotNull($row['image']);

        $this->asAdmin()->getJson('/api/v1/admin/hair-quiz/products?mode=sometimes')->assertStatus(422);
        $this->asAdmin()->getJson('/api/v1/admin/hair-quiz/products?per_page=5')->assertStatus(422);
    }

    #[Test]
    public function the_admin_sets_mode_step_and_tags(): void
    {
        $product = Product::factory()->create(['name' => 'Zzq Tag Me']);
        $type = HairType::factory()->create();
        $concern = HairConcern::factory()->create();

        $this->asAdmin()->putJson("/api/v1/admin/hair-quiz/products/{$product->id}", [
            'quiz_mode' => 'featured', 'quiz_step' => 'leave_in',
            'hair_type_ids' => [$type->id], 'hair_concern_ids' => [$concern->id],
        ])->assertOk()->assertJsonPath('data.quizMode', 'featured')->assertJsonPath('data.quizStep', 'leave_in');

        $this->assertSame([$type->id], $product->hairTypes()->pluck('hair_types.id')->all());

        $this->asAdmin()->putJson("/api/v1/admin/hair-quiz/products/{$product->id}", ['hair_type_ids' => [], 'quiz_step' => null])->assertOk();
        $this->assertSame(0, $product->hairTypes()->count());
        $this->assertNull($product->fresh()->quiz_step);
        $this->assertSame(1, $product->hairConcerns()->count(), 'tags not sent stay');

        $this->asAdmin()->putJson("/api/v1/admin/hair-quiz/products/{$product->id}", ['hair_type_ids' => [999999999]])->assertStatus(422);
        $this->asAdmin()->putJson("/api/v1/admin/hair-quiz/products/{$product->id}", ['quiz_mode' => 'loud'])->assertStatus(422);
        $this->asAdmin()->putJson('/api/v1/admin/hair-quiz/products/999999999', ['quiz_mode' => 'auto'])->assertNotFound();
    }

    #[Test]
    public function the_preview_runs_the_real_quiz(): void
    {
        $type = HairType::factory()->create();
        $concern = HairConcern::factory()->create();
        $shampoo = Product::factory()->create(['name' => 'Zzq Preview Shampoo', 'quiz_step' => 'shampoo', 'quantity' => 9, 'price' => 700]);
        $shampoo->hairTypes()->attach($type->id);
        $shampoo->hairConcerns()->attach($concern->id);

        $rows = $this->asAdmin()->postJson('/api/v1/admin/hair-quiz/preview', [
            'hair_type_id' => $type->id, 'concerns' => [$concern->id], 'steps' => ['shampoo'],
        ])->assertOk()->json('data');

        $row = collect($rows)->firstWhere('name', 'Zzq Preview Shampoo');
        $this->assertNotNull($row);
        $this->assertGreaterThan(0, $row['score']);
        $this->assertContains((int) $concern->id, $row['matchedNeedIds']);

        $this->asAdmin()->postJson('/api/v1/admin/hair-quiz/preview', [])->assertStatus(422);
        $this->asAdmin()->postJson('/api/v1/admin/hair-quiz/preview', ['hair_type_ids' => [$type->id], 'steps' => ['dance']])->assertStatus(422);
    }

    #[Test]
    public function the_quiz_pages_close_with_their_switch(): void
    {
        app(FeatureService::class)->update(['hair_quiz' => false]);

        $this->asAdmin()->getJson('/api/v1/admin/hair-quiz/products')->assertNotFound();
    }
}
