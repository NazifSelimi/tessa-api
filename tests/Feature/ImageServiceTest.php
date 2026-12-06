<?php

namespace Tests\Feature;

use App\Services\ImageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Product photo processing: the original is always kept; a card and a detail
 * copy are made; a product on a plain background is cut out to transparent.
 */
class ImageServiceTest extends TestCase
{
    private array $made = [];

    protected function tearDown(): void
    {
        foreach ($this->made as $asset) {
            @unlink(public_path('storage/images/' . $asset));
        }
        parent::tearDown();
    }

    /** A photo: background colour, an optional product rectangle, optional noisy border. */
    private function photo(int $w, int $h, array $bg, ?array $box = null, bool $noisyEdges = false, bool $transparent = false, string $ext = 'png'): UploadedFile
    {
        $img = imagecreatetruecolor($w, $h);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, $bg[0], $bg[1], $bg[2], $transparent ? 127 : 0));
        if ($box) {
            imagefilledrectangle($img, $box[0], $box[1], $box[2], $box[3], imagecolorallocate($img, 30, 60, 120));
        }
        if ($noisyEdges) {
            // Half the background dark: the edges don't share one colour.
            imagefilledrectangle($img, intdiv($w, 2), 0, $w - 1, $h - 1, imagecolorallocate($img, 20, 20, 20));
        }
        $path = tempnam(sys_get_temp_dir(), 'ph') . '.' . $ext;
        $ext === 'jpg' ? imagejpeg($img, $path, 90) : imagepng($img, $path);

        return new UploadedFile($path, 'Zz Shampoo 250ml.' . $ext, $ext === 'jpg' ? 'image/jpeg' : 'image/png', null, true);
    }

    private function store(UploadedFile $file, bool $normalize = true, ?ImageService $service = null): array
    {
        $assets = ($service ?? app(ImageService::class))->storeProductImageAssets($file, 'images', 400, 80, $normalize);
        $this->made = array_merge($this->made, array_column($assets, 'name'));

        return collect($assets)->keyBy('variant')->all();
    }

    #[Test]
    public function a_product_on_a_white_background_is_cut_out(): void
    {
        $assets = $this->store($this->photo(300, 300, [255, 255, 255], [100, 50, 200, 250]));

        $this->assertSame(['original', 'card', 'detail', 'transparent_master'], array_keys($assets));
        $this->assertSame('transparent', $assets['detail']['background']);
        $this->assertSame('transparent-master-extracted', $assets['transparent_master']['metadata']['strategy']);
        $this->assertSame('ready', $assets['card']['review_status']);
        $this->assertSame('Zz Shampoo 250ml', $assets['original']['alt']);
        foreach ($assets as $asset) {
            $this->assertFileExists(public_path('storage/images/' . $asset['name']));
        }

        $card = imagecreatefromwebp(public_path('storage/images/' . $assets['card']['name']));
        $this->assertSame([530, 633], [imagesx($card), imagesy($card)], 'the shop card size');
    }

    #[Test]
    public function a_busy_background_is_kept_and_marked_for_review(): void
    {
        $assets = $this->store($this->photo(200, 200, [240, 240, 240], [60, 60, 140, 140], noisyEdges: true));

        $this->assertArrayNotHasKey('transparent_master', $assets);
        $this->assertSame('opaque', $assets['detail']['background']);
        $this->assertSame('needs_review', $assets['detail']['review_status']);
    }

    #[Test]
    public function a_product_that_fills_the_photo_or_is_too_small_is_not_cut(): void
    {
        $full = $this->store($this->photo(200, 200, [255, 255, 255], [1, 1, 198, 198]));
        $this->assertArrayNotHasKey('transparent_master', $full, 'covers more than 92% of the photo');

        $tiny = $this->store($this->photo(200, 200, [255, 255, 255], [95, 95, 105, 105]));
        $this->assertArrayNotHasKey('transparent_master', $tiny, 'a product under 20px is noise');

        $blank = $this->store($this->photo(120, 120, [255, 255, 255]));
        $this->assertArrayNotHasKey('transparent_master', $blank, 'nothing to cut out');
    }

    #[Test]
    public function a_photo_that_is_already_transparent_is_used_as_the_master(): void
    {
        $assets = $this->store($this->photo(200, 200, [0, 0, 0], [50, 50, 150, 150], transparent: true), normalize: false);

        $this->assertSame('transparent-master-uploaded', $assets['transparent_master']['metadata']['strategy']);
    }

    #[Test]
    public function without_cleanup_requested_the_photo_is_ready_as_it_is(): void
    {
        $assets = $this->store($this->photo(900, 600, [200, 30, 30], null, ext: 'jpg'), normalize: false);

        $this->assertSame('ready', $assets['detail']['review_status']);
        $detail = imagecreatefromwebp(public_path('storage/images/' . $assets['detail']['name']));
        $this->assertSame(400, imagesx($detail), 'resized to the maximum width');
        $this->assertStringEndsWith('.jpg', $assets['original']['name']);
    }

    #[Test]
    public function a_file_that_is_not_an_image_is_kept_as_a_copy(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ph') . '.png';
        file_put_contents($path, 'not really a png');

        $assets = $this->store(new UploadedFile($path, 'broken.png', 'image/png', null, true));

        $this->assertSame('copied-original', $assets['detail']['metadata']['strategy']);
    }

    #[Test]
    public function without_the_image_library_the_upload_is_copied_unchanged(): void
    {
        $noGd = new class extends ImageService {
            protected function hasGd(): bool
            {
                return false;
            }
        };

        $assets = $this->store($this->photo(50, 50, [255, 255, 255]), true, $noGd);

        $this->assertSame(['original', 'detail'], array_keys($assets));
        $this->assertSame('needs_review', $assets['detail']['review_status']);
        $this->assertNull($noGd->webCopy('anything.png'));
    }

    #[Test]
    public function a_web_copy_is_made_only_from_a_real_image(): void
    {
        Storage::fake('public');
        $img = imagecreatetruecolor(1600, 800);
        ob_start();
        imagepng($img);
        Storage::disk('public')->put('images/big.png', ob_get_clean());
        Storage::disk('public')->put('images/text.png', 'hello');

        $copy = app(ImageService::class)->webCopy('images/big.png');

        $this->assertNotNull($copy);
        $this->assertStringEndsWith('.webp', $copy);
        $this->assertSame(1200, imagesx(imagecreatefromstring(Storage::disk('public')->get($copy))));
        $this->assertNull(app(ImageService::class)->webCopy('images/text.png'));
        $this->assertNull(app(ImageService::class)->webCopy('images/missing.png'));
    }
}
