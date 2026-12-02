<?php

namespace Tests\Feature;

use App\Jobs\EnhanceProductImage;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\SellerProfile;
use App\Models\User;
use App\Services\PhotoStudio\BackgroundRemover;
use App\Services\PhotoStudio\PhotoStudio;
use App\Services\PhotoStudio\SceneComposer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Concerns\FindsUntranslatedArabic;
use Tests\TestCase;

class PhotoStudioTest extends TestCase
{
    use FindsUntranslatedArabic, RefreshDatabase;

    private FakeBackgroundRemover $remover;

    private User $seller;

    private Product $product;

    private ProductImage $image;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
        $this->remover = new FakeBackgroundRemover;
        $this->app->instance(BackgroundRemover::class, $this->remover);

        $this->seller = User::factory()->create(['role' => 'seller', 'status' => 'active', 'first_name' => 'Nora', 'last_name' => 'Store']);
        $store = SellerProfile::create([
            'user_id' => $this->seller->id, 'store_name' => 'Nova Store', 'status' => 'approved', 'identity_verified_at' => now(),
        ]);
        $category = Category::create(['name' => 'Gadgets', 'slug' => 'gadgets']);
        $this->product = Product::create([
            'vendor_id' => $store->id, 'category_id' => $category->id,
            'name' => 'Blue Mug', 'description' => 'A blue mug.', 'slug' => 'blue-mug', 'sku' => 'SKU-MUG',
            'price' => 10000, 'stock_quantity' => 2, 'status' => 'active', 'admin_approved_at' => now(),
        ]);

        $photo = imagecreatetruecolor(400, 300);
        imagefill($photo, 0, 0, imagecolorallocate($photo, 90, 140, 60));
        ob_start();
        imagejpeg($photo);
        Storage::disk('public')->put('products/original.jpg', (string) ob_get_clean());

        $this->image = ProductImage::create([
            'product_id' => $this->product->id, 'path' => 'products/original.jpg', 'is_primary' => true, 'sort_order' => 0,
        ]);
    }

    public function test_seller_previews_every_scene_and_applies_one_keeping_the_original(): void
    {
        $studioUrl = route('seller.products.images.studio', [$this->product, $this->image]);

        $page = $this->actingAs($this->seller)->get($studioUrl)->assertOk();
        foreach (SceneComposer::SCENES as $scene) {
            $page->assertSee($scene['label']);
        }
        $page->assertSee('data:image/jpeg;base64,', false);

        $this->post($studioUrl, ['scene' => 'studio'])
            ->assertRedirect(route('seller.products.edit', $this->product));

        $image = $this->image->fresh();
        $this->assertSame('products/original.jpg', $image->original_path);
        $this->assertNotSame('products/original.jpg', $image->path);
        Storage::disk('public')->assertExists(['products/original.jpg', $image->path]);
        [$width, $height] = getimagesizefromstring(Storage::disk('public')->get($image->path));
        $this->assertSame([1200, 1200], [$width, $height]);

        // خلفية ثانية: النسخة السابقة تُحذف، الأصل يبقى، والقصّ لا يُعاد.
        $firstStudioPath = $image->path;
        $this->post($studioUrl, ['scene' => 'white'])->assertRedirect();

        $image->refresh();
        Storage::disk('public')->assertMissing($firstStudioPath);
        Storage::disk('public')->assertExists(['products/original.jpg', $image->path]);
        $this->assertSame('products/original.jpg', $image->original_path);
        $this->assertSame(1, $this->remover->calls);
    }

    public function test_seller_restores_the_original_photo(): void
    {
        $studioUrl = route('seller.products.images.studio', [$this->product, $this->image]);
        $this->actingAs($this->seller)->post($studioUrl, ['scene' => 'dark']);
        $studioPath = $this->image->fresh()->path;

        $this->delete($studioUrl)->assertRedirect(route('seller.products.edit', $this->product));

        $image = $this->image->fresh();
        $this->assertSame('products/original.jpg', $image->path);
        $this->assertNull($image->original_path);
        Storage::disk('public')->assertMissing($studioPath);
        Storage::disk('public')->assertExists('products/original.jpg');
    }

    public function test_app_previews_applies_and_restores(): void
    {
        $url = '/api/v1/seller/products/'.$this->product->id.'/images/'.$this->image->id.'/studio';
        $this->actingAs($this->seller, 'sanctum');

        $this->getJson($url)
            ->assertOk()
            ->assertJsonCount(count(SceneComposer::SCENES), 'scenes')
            ->assertJsonPath('scenes.0.key', 'white')
            ->assertJsonPath('can_restore', false);

        $this->postJson($url, ['scene' => 'nope'])->assertUnprocessable()->assertJsonValidationErrors('scene');

        $this->postJson($url, ['scene' => 'pink'])
            ->assertOk()
            ->assertJsonPath('image.id', $this->image->id)
            ->assertJsonPath('image.studio_edited', true);

        $this->deleteJson($url)
            ->assertOk()
            ->assertJsonPath('image.studio_edited', false);
        $this->deleteJson($url)->assertUnprocessable();
    }

    public function test_studio_is_hidden_when_the_remover_is_not_installed(): void
    {
        $this->remover->installed = false;

        $this->actingAs($this->seller)
            ->get(route('seller.products.edit', $this->product))
            ->assertOk()
            ->assertDontSee(route('seller.products.images.studio', [$this->product, $this->image]));
        $this->get(route('seller.products.images.studio', [$this->product, $this->image]))->assertNotFound();

        $this->actingAs($this->seller, 'sanctum')
            ->getJson('/api/v1/seller/products/'.$this->product->id.'/images/'.$this->image->id.'/studio')
            ->assertStatus(503);
    }

    public function test_edit_page_links_each_photo_to_the_studio(): void
    {
        $this->actingAs($this->seller)
            ->get(route('seller.products.edit', $this->product))
            ->assertOk()
            ->assertSee(route('seller.products.images.studio', [$this->product, $this->image]));
    }

    public function test_studio_and_edit_pages_are_translated(): void
    {
        $this->actingAs($this->seller);
        $problems = [];
        foreach (['en', 'tr'] as $locale) {
            $problems = [
                ...$problems,
                ...$this->arabicLeftIn($locale, 'studio', route('seller.products.images.studio', [$this->product, $this->image])),
                ...$this->arabicLeftIn($locale, 'edit product with photo', route('seller.products.edit', $this->product)),
            ];
        }

        $this->assertSame([], $problems, "Untranslated Arabic:\n".implode("\n", $problems));
    }

    public function test_a_failed_cut_shows_a_message_and_changes_nothing(): void
    {
        $this->remover->fails = true;

        $this->actingAs($this->seller)
            ->get(route('seller.products.images.studio', [$this->product, $this->image]))
            ->assertRedirect(route('seller.products.edit', $this->product))
            ->assertSessionHas('error');

        $this->actingAs($this->seller, 'sanctum')
            ->getJson('/api/v1/seller/products/'.$this->product->id.'/images/'.$this->image->id.'/studio')
            ->assertUnprocessable()
            ->assertJsonStructure(['message']);

        $this->assertSame('products/original.jpg', $this->image->fresh()->path);
    }

    public function test_new_photos_are_enhanced_in_the_background_when_the_seller_asks(): void
    {
        Queue::fake();
        $fields = [
            'category_id' => $this->product->category_id, 'name' => 'Red Mug', 'sku' => 'SKU-RED', 'price' => 50,
            'stock_quantity' => 3, 'status' => 'draft',
        ];

        $this->actingAs($this->seller)->get(route('seller.products.create'))->assertOk()->assertSee('name="enhance_images"', false);

        $this->post(route('seller.products.store'), [...$fields, 'images' => [UploadedFile::fake()->image('a.jpg', 400, 300)]])
            ->assertRedirect(route('seller.products.index'));
        $created = Product::where('sku', 'SKU-RED')->firstOrFail();
        Queue::assertNothingPushed();

        $this->put(route('seller.products.update', $created), [
            ...$fields, 'enhance_images' => '1', 'images' => [UploadedFile::fake()->image('b.jpg', 400, 300)],
        ])->assertRedirect(route('seller.products.index'))->assertSessionHas('success', fn ($message) => str_contains($message, 'دقيقة'));

        // الصورة الجديدة فقط، لا القديمة
        $newestId = (int) $created->images()->max('id');
        Queue::assertPushed(EnhanceProductImage::class, 1);
        Queue::assertPushed(EnhanceProductImage::class, fn ($job) => $job->imageId === $newestId);

        $this->actingAs($this->seller, 'sanctum')->post('/api/v1/seller/products/'.$created->id, [
            ...$fields, 'enhance_images' => '1', 'images' => [UploadedFile::fake()->image('c.jpg', 400, 300)],
        ], ['Accept' => 'application/json'])->assertOk();
        Queue::assertPushed(EnhanceProductImage::class, 2);
    }

    public function test_the_background_job_puts_the_photo_on_white_and_keeps_the_original(): void
    {
        (new EnhanceProductImage($this->image->id))->handle(app(PhotoStudio::class));

        $image = $this->image->fresh();
        $this->assertSame('products/original.jpg', $image->original_path);
        Storage::disk('public')->assertExists($image->path);

        // مرة ثانية لا تعيد التحسين
        (new EnhanceProductImage($this->image->id))->handle(app(PhotoStudio::class));
        $this->assertSame($image->path, $this->image->fresh()->path);
        $this->assertSame(1, $this->remover->calls);
    }

    public function test_deleting_an_edited_photo_removes_the_kept_original_and_the_cut(): void
    {
        $studioUrl = route('seller.products.images.studio', [$this->product, $this->image]);
        $this->actingAs($this->seller)->post($studioUrl, ['scene' => 'cream']);
        $this->assertCount(1, Storage::disk('local')->allFiles('studio-cutouts'));

        $this->delete(route('seller.products.images.destroy', [$this->product, $this->image->fresh()]))->assertRedirect();

        Storage::disk('public')->assertMissing('products/original.jpg');
        $this->assertSame([], Storage::disk('public')->allFiles('products'));
        $this->assertSame([], Storage::disk('local')->allFiles('studio-cutouts'));
    }
}

/** بديل أداة القصّ: مستطيل أحمر في وسط صورة شفافة. */
class FakeBackgroundRemover implements BackgroundRemover
{
    public bool $installed = true;

    public bool $fails = false;

    public int $calls = 0;

    public function available(): bool
    {
        return $this->installed;
    }

    public function remove(string $imagePath): string
    {
        $this->calls++;
        if ($this->fails) {
            throw new RuntimeException('boom');
        }

        $cutout = imagecreatetruecolor(300, 300);
        imagealphablending($cutout, false);
        imagesavealpha($cutout, true);
        imagefill($cutout, 0, 0, imagecolorallocatealpha($cutout, 0, 0, 0, 127));
        imagefilledrectangle($cutout, 100, 75, 200, 225, imagecolorallocatealpha($cutout, 220, 30, 30, 0));

        ob_start();
        imagepng($cutout);

        return (string) ob_get_clean();
    }
}
