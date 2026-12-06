<?php

namespace Tests\Feature;

use App\Models\Image;
use App\Models\Product;
use App\Models\User;
use App\Services\FeatureService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Admin → photo review: photo health of every product and candidate photos to approve. */
class CatalogImageCandidateTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    private string $audit;

    protected function setUp(): void
    {
        parent::setUp();
        app(FeatureService::class)->update(['image_review' => true]);
        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->audit = storage_path('app/catalog-audits/9999-zztest-image-replacement');
        File::deleteDirectory($this->audit);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->audit);
        parent::tearDown();
    }

    private function asAdmin()
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->admin->createToken('t')->plainTextToken);
    }

    private function installAudit(Product $product): void
    {
        File::ensureDirectoryExists($this->audit . '/downloads');
        File::put($this->audit . '/downloads/candidate.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));
        File::put($this->audit . '/image_replacement_manifest.json', json_encode(['rows' => [
            ['product_id' => $product->id, 'candidate_rank' => 1, 'current_primary_image' => 'old/photo.webp', 'downloaded_path' => 'downloads/candidate.png'],
            ['product_id' => $product->id, 'candidate_rank' => 2, 'current_primary_image' => 'https://cdn.example/x.jpg', 'downloaded_path' => 'downloads/missing.png'],
            ['product_id' => $product->id, 'candidate_rank' => 3, 'current_primary_image' => ''],
        ]]));
    }

    #[Test]
    public function photo_health_counts_filters_searches_and_sorts(): void
    {
        $noPhoto = Product::factory()->create(['name' => 'Zzimg Without Photo']);
        $noPhoto->images()->delete();
        $review = Product::factory()->create(['name' => 'Zzimg Needs Review']);
        $review->images()->update(['review_status' => 'needs_review']);
        $approved = Product::factory()->create(['name' => 'Zzimg Approved']);
        $approved->images()->update(['review_status' => 'approved', 'variant' => 'card']);
        $approved->images()->create(['name' => 'test/extra.webp', 'variant' => 'detail']);

        $health = fn (string $q) => $this->asAdmin()->getJson('/api/v1/admin/catalog-image-health?search=Zzimg&limit=100&' . $q)->assertOk()->json();

        $all = $health('');
        $this->assertGreaterThanOrEqual(1, $all['summary']['missing']);
        $this->assertSame(['Zzimg Approved', 'Zzimg Needs Review', 'Zzimg Without Photo'], array_column($all['products'], 'name'));
        $this->assertSame(['Zzimg Without Photo'], array_column($health('status=missing')['products'], 'name'));
        $this->assertSame(['Zzimg Needs Review'], array_column($health('status=needs_review')['products'], 'name'));
        $this->assertSame(['Zzimg Approved'], array_column($health('status=approved')['products'], 'name'));
        $this->assertSame('Zzimg Without Photo', $health('sort=name_desc')['products'][0]['name']);
        $this->assertSame('Zzimg Approved', $health('sort=images_desc')['products'][0]['name']);
        $this->assertSame('Zzimg Approved', $health('sort=newest')['products'][0]['name']);
        $this->assertSame('Zzimg Without Photo', $health('sort=images_asc')['products'][0]['name']);

        $this->asAdmin()->getJson('/api/v1/admin/catalog-image-health?status=blurry')->assertStatus(422);
    }

    #[Test]
    public function without_an_audit_the_candidate_pages_say_so(): void
    {
        $product = Product::factory()->create();
        if (glob(storage_path('app/catalog-audits/*-image-replacement/image_replacement_manifest.json'))) {
            $this->markTestSkipped('A real audit is installed in this copy.');
        }

        $this->asAdmin()->getJson('/api/v1/admin/catalog-image-candidates')->assertNotFound();
        $this->asAdmin()->postJson("/api/v1/admin/catalog-image-candidates/{$product->id}/approve", ['rank' => 1])->assertNotFound();
        $this->get(URL::temporarySignedRoute('admin.catalog-image-candidates.preview', now()->addHour(), ['productId' => $product->id]))->assertNotFound();
    }

    #[Test]
    public function candidates_are_listed_with_signed_previews_and_decisions(): void
    {
        $product = Product::factory()->create();
        $this->installAudit($product);

        $data = $this->asAdmin()->getJson('/api/v1/admin/catalog-image-candidates')->assertOk()->json();
        $this->assertSame('9999-zztest-image-replacement', $data['audit']);
        $this->assertStringEndsWith('/storage/images/old/photo.webp', $data['candidates'][0]['current_image_url']);
        $this->assertSame('https://cdn.example/x.jpg', $data['candidates'][1]['current_image_url']);
        $this->assertNull($data['candidates'][2]['current_image_url']);
        $this->assertStringContainsString('signature=', $data['candidates'][0]['preview_url']);

        $this->get($data['candidates'][0]['preview_url'])->assertOk();
        $this->get($data['candidates'][1]['preview_url'])->assertNotFound();
        $this->get("/api/v1/admin/catalog-image-candidates/{$product->id}/preview?rank=1")->assertForbidden();
    }

    #[Test]
    public function a_review_decision_is_saved_without_touching_the_photos(): void
    {
        $product = Product::factory()->create();
        $this->installAudit($product);
        $before = $product->images()->pluck('name')->all();

        $this->asAdmin()->postJson("/api/v1/admin/catalog-image-candidates/{$product->id}/approve", ['rank' => 1, 'note' => 'Looks right'])->assertOk();
        $this->asAdmin()->postJson("/api/v1/admin/catalog-image-candidates/{$product->id}/approve", ['rank' => 2, 'status' => 'rejected', 'audit' => '9999-zztest-image-replacement'])->assertOk();

        $reviews = json_decode(File::get($this->audit . '/admin_reviews.json'), true);
        $this->assertSame('approved', $reviews["{$product->id}:1"]['status']);
        $this->assertSame('rejected', $reviews["{$product->id}:2"]['status']);
        $this->assertSame($before, $product->images()->pluck('name')->all());

        $listed = $this->asAdmin()->getJson('/api/v1/admin/catalog-image-candidates')->json('candidates.0.admin_review');
        $this->assertSame('Looks right', $listed['note']);

        $this->asAdmin()->postJson("/api/v1/admin/catalog-image-candidates/{$product->id}/approve", ['rank' => 9])->assertNotFound();
        $this->asAdmin()->postJson("/api/v1/admin/catalog-image-candidates/{$product->id}/approve", ['rank' => 1, 'audit' => 'older-audit'])->assertStatus(409);
        $this->asAdmin()->postJson("/api/v1/admin/catalog-image-candidates/{$product->id}/approve", ['rank' => 1, 'status' => 'maybe'])->assertStatus(422);
    }
}
