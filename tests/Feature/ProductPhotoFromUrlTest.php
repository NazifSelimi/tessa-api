<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\Admin\ProductImageUrlController;
use App\Models\Product;
use App\Models\User;
use App\Services\FeatureService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Adding a product photo from a web address must never reach the server's own network. */
class ProductPhotoFromUrlTest extends TestCase
{
    use DatabaseTransactions;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        app(FeatureService::class)->update(['image_review' => true]);
        $this->token = User::factory()->create(['role' => User::ROLE_ADMIN])->createToken('t')->plainTextToken;

        // Fake DNS: names map to fixed addresses, so the test needs no internet.
        $this->app->bind(ProductImageUrlController::class, fn () => new class extends ProductImageUrlController {
            protected function resolve(string $host): array
            {
                return [
                    'shop-photos.example' => ['93.184.216.34'],
                    'cdn.example' => ['151.101.1.1'],
                    'evil-internal.example' => ['10.0.0.5'],
                    'metadata.example' => ['169.254.169.254'],
                    'mixed.example' => ['93.184.216.35', '127.0.0.1'],
                ][$host] ?? (filter_var($host, FILTER_VALIDATE_IP) ? [$host] : []);
            }
        });
    }

    private function fromUrl(Product $product, string $url)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->token)->postJson("/api/v1/admin/products/{$product->id}/images/from-url", ['url' => $url]);
    }

    #[Test]
    public function internal_addresses_are_refused_directly_and_by_name(): void
    {
        Http::fake();
        $product = Product::factory()->create();

        foreach (['http://127.0.0.1/x.png', 'http://10.0.0.5/x.png', 'http://192.168.1.1/x.png', 'http://169.254.169.254/latest/meta-data',
            'http://evil-internal.example/x.png', 'http://metadata.example/x.png', 'http://mixed.example/x.png'] as $url) {
            $this->fromUrl($product, $url)->assertStatus(422);
        }
        $this->fromUrl($product, 'http://no-such-host.example/x.png')->assertStatus(422)->assertSee('could not be found');
        $this->fromUrl($product, 'ftp://shop-photos.example/x.png')->assertStatus(422);
        Http::assertNothingSent();
    }

    #[Test]
    public function a_redirect_to_an_internal_address_is_refused(): void
    {
        Http::fake(['shop-photos.example/*' => Http::response('', 302, ['Location' => 'http://evil-internal.example/admin.png'])]);

        $this->fromUrl(Product::factory()->create(), 'https://shop-photos.example/photo.png')->assertStatus(422)->assertSee('not allowed');
        Http::assertSentCount(1);
    }

    #[Test]
    public function endless_redirects_stop(): void
    {
        Http::fake(['cdn.example/*' => Http::response('', 301, ['Location' => '/again'])]);

        $this->fromUrl(Product::factory()->create(), 'https://cdn.example/start')->assertStatus(422)->assertSee('Too many redirects');
    }

    #[Test]
    public function only_real_small_images_are_saved(): void
    {
        Http::fake([
            'shop-photos.example/page' => Http::response('<html>no</html>'),
            'shop-photos.example/missing' => Http::response('', 404),
            'shop-photos.example/huge' => Http::response(str_repeat('a', 10 * 1024 * 1024 + 1)),
        ]);
        $product = Product::factory()->create();

        $this->fromUrl($product, 'https://shop-photos.example/page')->assertStatus(422)->assertSee('not a JPG, PNG or WebP');
        $this->fromUrl($product, 'https://shop-photos.example/missing')->assertStatus(422)->assertSee('HTTP 404');
        $this->fromUrl($product, 'https://shop-photos.example/huge')->assertStatus(422)->assertSee('larger than 10 MB');
    }

    #[Test]
    public function a_photo_found_after_a_redirect_is_added_to_the_gallery(): void
    {
        Http::fake([
            'shop-photos.example/short' => Http::response('', 302, ['Location' => 'https://cdn.example/full.png']),
            'cdn.example/full.png' => Http::response(base64_decode(self::PNG)),
        ]);
        $product = Product::factory()->create();
        $before = $product->images()->count();

        $this->fromUrl($product, 'https://shop-photos.example/short')->assertSuccessful();

        $this->assertSame($before + 1, $product->images()->count(), 'added, never replacing a photo');
    }

    #[Test]
    public function the_editor_preview_returns_the_picture_without_saving(): void
    {
        Http::fake(['cdn.example/*' => Http::response(base64_decode(self::PNG))]);
        $product = Product::factory()->create();
        $before = $product->images()->count();

        $response = $this->withToken($this->token)->post('/api/v1/admin/products/image-preview', ['url' => 'https://cdn.example/p.png'], ['Accept' => 'application/json'])
            ->assertOk();

        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame($before, $product->images()->count());
    }
}
