<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\User;
use App\Services\ImageSearch\ImageEmbedder;
use App\Services\ImageSearch\ImageVectors;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\FindsUntranslatedArabic;
use Tests\TestCase;

/** البحث بالصورة (الموقع والتطبيق): بصمات صور المنتجات، والمنتجات الأشبه بصورة الزبون أولاً. */
class ImageSearchTest extends TestCase
{
    use FindsUntranslatedArabic, RefreshDatabase;

    private FakeImageEmbedder $embedder;

    private SellerProfile $store;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->embedder = new FakeImageEmbedder;
        $this->app->instance(ImageEmbedder::class, $this->embedder);

        $seller = User::factory()->create(['role' => 'seller', 'status' => 'active']);
        $this->store = SellerProfile::create(['user_id' => $seller->id, 'store_name' => 'Nova Store', 'status' => 'approved']);
        $this->category = Category::create(['name' => 'Bags', 'slug' => 'bags']);
    }

    /** صورة بلون واحد: البصمة الوهمية هي اللون. */
    private function colorPng(array $rgb): string
    {
        $image = imagecreatetruecolor(400, 400);
        imagefill($image, 0, 0, imagecolorallocate($image, ...$rgb));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function product(string $name, array $rgb, array $attributes = []): Product
    {
        $product = Product::create($attributes + [
            'vendor_id' => $this->store->id, 'category_id' => $this->category->id, 'name' => $name, 'description' => 'Item',
            'slug' => Str::slug($name).'-'.Str::random(4), 'sku' => 'SKU-'.Str::random(6), 'price' => 10000,
            'stock_quantity' => 5, 'status' => 'active', 'admin_approved_at' => now(),
        ]);
        $path = 'products/'.Str::random(10).'.png';
        Storage::disk('public')->put($path, $this->colorPng($rgb));
        $product->images()->create(['path' => $path, 'is_primary' => true]);

        return $product;
    }

    private function photo(array $rgb): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('look.png', $this->colorPng($rgb));
    }

    public function test_new_and_changed_product_images_get_a_fingerprint(): void
    {
        $red = $this->product('Red Bag', [255, 0, 0]);
        $image = $red->images()->first();
        $missing = $red->images()->create(['path' => 'products/gone.png']);

        $this->artisan('products:index-images')->assertSuccessful();

        $image->refresh();
        $this->assertSame($image->path, $image->search_vector_path);
        $this->assertEqualsWithDelta(1.0, ImageVectors::decode($image->search_vector)[0], 0.001);
        $this->assertNull($missing->fresh()->search_vector, 'a missing file is marked done without a fingerprint');
        $this->assertSame('products/gone.png', $missing->fresh()->search_vector_path);

        // البائع حسّن الصورة في الاستوديو: مسار جديد، فبصمة جديدة
        Storage::disk('public')->put('products/blue.png', $this->colorPng([0, 0, 255]));
        $image->update(['path' => 'products/blue.png']);
        $this->embedder->calls = 0;
        $this->artisan('products:index-images')->assertSuccessful();

        $this->assertEqualsWithDelta(1.0, ImageVectors::decode($image->fresh()->search_vector)[2], 0.001);
        $this->assertSame(1, $this->embedder->calls, 'only the changed image is sent to the model');
    }

    public function test_the_website_shows_the_visible_products_that_look_like_the_photo(): void
    {
        $red = $this->product('Red Bag', [255, 0, 0]);
        $orange = $this->product('Orange Bag', [255, 140, 0]);
        $this->product('Blue Bag', [0, 0, 255]);
        $this->product('Hidden Red Bag', [250, 0, 0], ['status' => 'draft']);
        $this->artisan('products:index-images');
        $filesBefore = count(Storage::disk('public')->allFiles());

        $this->get(route('search'))->assertSee('data-image-search-link', false);
        $this->get(route('search.image'))->assertOk()->assertSee('صوّر أو اختار صورة');

        $this->post(route('search.image.results'), ['image' => $this->photo([240, 10, 10])])
            ->assertOk()
            ->assertSee('منتجات بتشبه صورتك')
            ->assertSeeInOrder(['data-image-result="'.$red->id.'"', 'data-image-result="'.$orange->id.'"'], false)
            ->assertDontSee('Blue Bag')
            ->assertDontSee('Hidden Red Bag')
            ->assertSee('data:image/jpeg;base64,', false);

        $this->assertCount($filesBefore, Storage::disk('public')->allFiles(), 'the customer photo is not saved');
    }

    public function test_the_app_gets_the_similar_products_most_alike_first(): void
    {
        $red = $this->product('Red Bag', [255, 0, 0]);
        $orange = $this->product('Orange Bag', [255, 140, 0]);
        $this->product('Blue Bag', [0, 0, 255]);
        $this->artisan('products:index-images');

        $this->post('/api/v1/search/image', ['image' => $this->photo([240, 10, 10])], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('meta.count', 2)
            ->assertJsonPath('data.0.id', $red->id)
            ->assertJsonPath('data.1.id', $orange->id);

        $this->post('/api/v1/search/image', ['image' => $this->photo([0, 255, 0])], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('meta.count', 0);

        $this->post('/api/v1/search/image', ['image' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('image');
    }

    public function test_the_page_and_its_results_are_translated(): void
    {
        $this->product('Red Bag', [255, 0, 0]);
        $this->artisan('products:index-images');

        $problems = [];
        foreach (['en', 'tr'] as $locale) {
            $problems = [...$problems, ...$this->arabicLeftIn($locale, 'image search', route('search.image'))];
        }
        $this->assertSame([], $problems, "Untranslated Arabic:\n".implode("\n", $problems));

        $this->withSession(['locale' => 'en'])->post(route('search.image.results'), ['image' => $this->photo([0, 255, 0])])
            ->assertOk()
            ->assertSee('Products that look like your photo')
            ->assertSee("We couldn't find products like your photo", false)
            ->assertDontSee('ما لقينا');
    }

    public function test_without_the_model_the_feature_hides_and_explains(): void
    {
        $this->embedder->installed = false;

        $this->get(route('search'))->assertOk()->assertDontSee('data-image-search-link', false);
        $this->get(route('search.image'))->assertNotFound();
        $this->post('/api/v1/search/image', ['image' => $this->photo([255, 0, 0])], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'البحث بالصورة غير متاح حالياً، جرّب البحث بالكلمات.');
    }
}

/** بصمة وهمية: لون منتصف الصورة كمتجه طوله 1. */
class FakeImageEmbedder implements ImageEmbedder
{
    public bool $installed = true;

    public int $calls = 0;

    public function available(): bool
    {
        return $this->installed;
    }

    public function embed(array $imagePaths): array
    {
        $this->calls += count($imagePaths);

        return array_map(function (string $path) {
            $image = @imagecreatefromstring((string) @file_get_contents($path));
            if ($image === false) {
                return null;
            }
            $rgb = imagecolorsforindex($image, imagecolorat($image, (int) (imagesx($image) / 2), (int) (imagesy($image) / 2)));
            $vector = [(float) $rgb['red'], (float) $rgb['green'], (float) $rgb['blue']];
            $length = sqrt(array_sum(array_map(fn ($v) => $v * $v, $vector))) ?: 1.0;

            return array_map(fn ($v) => $v / $length, $vector);
        }, $imagePaths);
    }
}
