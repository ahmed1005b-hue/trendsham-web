<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\SellerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * مراجعة المنتجات: تغيير محتوى منتج ظاهر يعيده للمراجعة، الحفظ لا يرجّع كمية بيعت أثناء فتح الصفحة،
 * الإضافة السريعة للكمية آمنة، ولا خصم وهمي ولا سعر صفر.
 */
class ProductReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->category = Category::create(['name' => 'c', 'slug' => 'c']);
    }

    /** @return array{0: User, 1: Product} */
    private function liveProduct(int $stock = 5): array
    {
        $user = User::factory()->create(['role' => 'seller']);
        $vendor = SellerProfile::create(['user_id' => $user->id, 'store_name' => 'متجر', 'status' => 'approved', 'commission_rate' => 10]);
        $product = Product::create([
            'vendor_id' => $vendor->id, 'category_id' => $this->category->id, 'name' => 'قميص', 'slug' => 'p-'.Str::random(6),
            'description' => "سطر\nثاني", 'sku' => 'SKU-'.Str::random(8), 'price' => 10000, 'stock_quantity' => $stock,
            'status' => 'active', 'admin_approved_at' => now(),
        ]);

        return [$user, $product];
    }

    private function form(Product $product, array $extra = []): array
    {
        return $extra + [
            'category_id' => $product->category_id, 'name' => $product->name, 'description' => $product->description,
            'sku' => $product->sku, 'price' => 100, 'stock_quantity' => $product->stock_quantity, 'status' => 'active',
        ];
    }

    public function test_changing_what_the_admin_approved_sends_the_product_back_to_review(): void
    {
        [$user, $product] = $this->liveProduct();

        // السعر والكمية لا يحتاجان مراجعة، ولا فرق أسطر الوصف بين الموقع والتطبيق
        $this->actingAs($user)->put(route('seller.products.update', $product), $this->form($product, ['price' => 90, 'stock_quantity' => 7, 'description' => "سطر\r\nثاني"]))
            ->assertSessionHas('success', 'تم تحديث المنتج.');
        $this->assertTrue($product->fresh()->isLive());

        $this->actingAs($user)->put(route('seller.products.update', $product), $this->form($product->fresh(), ['name' => 'شيء آخر']))
            ->assertSessionHas('success', Product::BACK_TO_REVIEW_MESSAGE);
        $this->assertFalse($product->fresh()->isLive());
        $this->assertTrue(Product::pendingReview()->whereKey($product->id)->exists());

        $product->fresh()->update(['admin_approved_at' => now()]);
        $this->actingAs($user, 'sanctum')->post('/api/v1/seller/products/'.$product->id, $this->form($product->fresh(), ['description' => 'وصف جديد']), ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('message', Product::BACK_TO_REVIEW_MESSAGE);
        $this->assertFalse($product->fresh()->isLive());
    }

    public function test_saving_the_form_keeps_what_was_sold_while_it_was_open(): void
    {
        [$user, $product] = $this->liveProduct(5);
        $variant = $product->variants()->create(['size' => 'M', 'stock_quantity' => 5, 'is_active' => true, 'price_adjustment' => 0]);
        $snapshot = json_encode(['product' => 5, 'variants' => [$variant->id => 5]]);

        // بيعت قطعتان بعد فتح النموذج
        $variant->decrement('stock_quantity', 2);
        $product->adjustStock(-2, 'sale');

        // البائع لم يلمس الكمية: تبقى 3
        $this->actingAs($user)->put(route('seller.products.update', $product), $this->form($product, [
            'stock_quantity' => 5, 'stock_snapshot' => $snapshot,
            'variant_size' => ['M'], 'variant_stock_quantity' => [5], 'replace_variants' => 1,
        ]))->assertSessionHasNoErrors();
        $this->assertSame(3, (int) $variant->fresh()->stock_quantity);
        $this->assertSame(3, (int) $product->fresh()->stock_quantity);

        // منتج بلا ألوان: البائع أضاف 4 فوق ما رآه (5 → 9) بعد بيع قطعة → 8
        [$user2, $plain] = $this->liveProduct(5);
        $plain->adjustStock(-1, 'sale');
        $this->actingAs($user2, 'sanctum')->post('/api/v1/seller/products/'.$plain->id, $this->form($plain, [
            'stock_quantity' => 9, 'stock_snapshot' => json_encode(['product' => 5]),
        ]), ['Accept' => 'application/json'])->assertOk();
        $this->assertSame(8, (int) $plain->fresh()->stock_quantity);
    }

    public function test_quick_stock_counts_from_the_current_quantity(): void
    {
        [$user, $product] = $this->liveProduct(5);
        $stale = Product::find($product->id);
        $product->adjustStock(-2, 'sale');

        $this->actingAs($user, 'sanctum')->putJson("/api/v1/seller/products/{$stale->id}/quick-stock", ['change' => 4])
            ->assertOk()->assertJsonPath('stock_quantity', 7);
        $this->assertSame(7, (int) $product->fresh()->stock_quantity);
    }

    public function test_no_fake_discount_and_no_free_product(): void
    {
        [$user, $product] = $this->liveProduct();

        $this->actingAs($user)->put(route('seller.products.update', $product), $this->form($product, ['price' => 100, 'compare_at_price' => 1000]))
            ->assertSessionHasErrors('compare_at_price');
        $this->actingAs($user)->put(route('seller.products.update', $product), $this->form($product, ['price' => 100, 'compare_at_price' => 80]))
            ->assertSessionHasErrors('compare_at_price');
        $this->actingAs($user, 'sanctum')->post('/api/v1/seller/products/'.$product->id, $this->form($product, ['price' => 0]), ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('price');

        $this->actingAs($user)->put(route('seller.products.update', $product), $this->form($product, ['price' => 100, 'compare_at_price' => 200]))
            ->assertSessionHasNoErrors();
        $this->assertSame(50, $product->fresh()->discount_percentage);
    }

    public function test_a_new_photo_on_a_live_product_needs_review(): void
    {
        [$user, $product] = $this->liveProduct();
        ProductImage::create(['product_id' => $product->id, 'path' => 'products/a.jpg', 'is_primary' => true, 'sort_order' => 1]);

        $this->actingAs($user)->put(route('seller.products.update', $product), $this->form($product, [
            'images' => [UploadedFile::fake()->image('b.jpg', 600, 600)],
        ]))->assertSessionHas('success', Product::BACK_TO_REVIEW_MESSAGE);
        $this->assertFalse($product->fresh()->isLive());
    }
}
