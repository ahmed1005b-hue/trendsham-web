<?php

namespace Tests\Feature;

use App\Models\CartItem;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Review;
use App\Models\SellerProfile;
use App\Models\Showcase;
use App\Models\ShowcaseSlot;
use App\Models\Story;
use App\Models\User;
use App\Services\ShowcaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * مراجعة الكتالوج: صفحة القسم الرئيسي تعرض أقسامه الفرعية، لا يظهر ولا يُباع منتج متجر غير معتمد،
 * بنود سلة لا تُشترى تُعلَّم وتُرفض بوضوح، والبحث واحد في الموقع والتطبيق.
 */
class CatalogReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private Category $root;

    private Category $child;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = Category::create(['name' => 'أزياء', 'slug' => 'fashion', 'is_active' => true]);
        $this->child = Category::create(['name' => 'قمصان', 'slug' => 'shirts', 'parent_id' => $this->root->id, 'is_active' => true]);
    }

    private function store(string $status = 'approved', string $name = 'متجر النور'): SellerProfile
    {
        $user = User::factory()->create(['role' => 'seller']);

        return SellerProfile::create(['user_id' => $user->id, 'store_name' => $name, 'status' => $status, 'commission_rate' => 10]);
    }

    private function product(SellerProfile $store, array $attributes = []): Product
    {
        return Product::create($attributes + [
            'vendor_id' => $store->id, 'category_id' => $this->child->id, 'name' => 'قميص قطن', 'slug' => 'p-'.Str::random(8),
            'description' => 'وصف', 'sku' => 'SKU-'.Str::random(8), 'price' => 10000, 'stock_quantity' => 5,
            'status' => 'active', 'admin_approved_at' => now(),
        ]);
    }

    private function checkoutPayload(): array
    {
        return ['shipping_name' => 'زبون', 'shipping_phone' => '0999999999', 'shipping_address' => 'دمشق', 'payment_method' => 'cash_on_delivery', 'cod_confirmed' => true];
    }

    public function test_main_category_page_lists_products_of_its_sub_categories_on_web_and_app(): void
    {
        $product = $this->product($this->store(), ['name' => 'قميص في قسم فرعي']);

        $this->get(route('categories.show', $this->root))->assertOk()->assertSee('قميص في قسم فرعي');
        $this->getJson('/api/v1/categories/fashion?per_page=100000')
            ->assertOk()->assertJsonPath('data.0.id', $product->id)->assertJsonPath('meta.per_page', 100);
    }

    public function test_products_of_a_store_that_is_not_approved_are_hidden_and_cannot_be_bought(): void
    {
        foreach (['rejected', 'pending', 'suspended'] as $status) {
            $product = $this->product($this->store($status), ['name' => 'منتج '.$status]);
            $this->assertFalse($product->fresh()->isLive());
            $this->assertFalse(Product::publiclyVisible()->whereKey($product->id)->exists());
        }
        $this->getJson('/api/v1/search?q=منتج')->assertOk()->assertJsonCount(0, 'data');

        $customer = User::factory()->create(['role' => 'customer']);
        $this->actingAs($customer, 'sanctum')->postJson('/api/v1/cart', ['product_id' => $product->id])->assertNotFound();
    }

    public function test_sold_out_line_is_not_saved_with_zero_quantity_and_checkout_refuses_it(): void
    {
        $product = $this->product($this->store(), ['stock_quantity' => 0]);
        $customer = User::factory()->create(['role' => 'customer']);
        $item = CartItem::create(['user_id' => $customer->id, 'product_id' => $product->id, 'quantity' => 1]);

        $this->actingAs($customer)->put(route('customer.cart.update', $item), ['quantity' => 2])->assertSessionHas('error');
        $this->actingAs($customer, 'sanctum')->putJson("/api/v1/cart/{$item->id}", ['quantity' => 2])->assertStatus(422);
        $this->assertSame(1, (int) $item->fresh()->quantity);

        // بند قديم بكمية صفر لا يمر من إتمام الطلب
        $item->update(['quantity' => 0]);
        $product->update(['stock_quantity' => 0]);
        $this->actingAs($customer)->post('/customer/checkout', $this->checkoutPayload())
            ->assertRedirect(route('customer.cart.index'))->assertSessionHas('error');
        $this->actingAs($customer, 'sanctum')->postJson('/api/v1/checkout', $this->checkoutPayload())
            ->assertStatus(422)->assertJsonPath('code', 'cart_item_unavailable')->assertJsonPath('cart_item_id', $item->id);
        $this->assertSame(0, Order::count());
    }

    public function test_old_line_without_colour_or_size_is_flagged_and_refused_after_the_seller_adds_variants(): void
    {
        $product = $this->product($this->store(), ['stock_quantity' => 3]);
        $customer = User::factory()->create(['role' => 'customer']);
        $item = CartItem::create(['user_id' => $customer->id, 'product_id' => $product->id, 'quantity' => 1, 'unit_price' => 10000, 'original_unit_price' => 10000]);
        $product->variants()->create(['size' => 'M', 'stock_quantity' => 3, 'is_active' => true, 'price_adjustment' => 0]);

        $this->actingAs($customer, 'sanctum')->getJson('/api/v1/cart')
            ->assertOk()
            ->assertJsonPath('items.0.available', false)
            ->assertJsonPath('items.0.unavailable_reason', 'اختر اللون/المقاس: احذف المنتج وأعد إضافته بعد الاختيار.');
        $this->actingAs($customer)->get(route('customer.cart.index'))->assertOk()->assertSee('غير متاح للشراء');

        $this->actingAs($customer)->post('/customer/checkout', $this->checkoutPayload())
            ->assertRedirect(route('customer.cart.index'))
            ->assertSessionHas('error', 'لا يمكن إتمام الطلب بسبب "قميص قطن": اختر اللون/المقاس: احذف المنتج وأعد إضافته بعد الاختيار.');
        $this->actingAs($customer, 'sanctum')->postJson('/api/v1/checkout', $this->checkoutPayload())->assertStatus(422);
        $this->assertSame(0, Order::count());
    }

    public function test_available_cart_line_is_flagged_available(): void
    {
        $product = $this->product($this->store());
        $customer = User::factory()->create(['role' => 'customer']);
        CartItem::create(['user_id' => $customer->id, 'product_id' => $product->id, 'quantity' => 2]);

        $this->actingAs($customer, 'sanctum')->getJson('/api/v1/cart')
            ->assertOk()->assertJsonPath('items.0.available', true)->assertJsonPath('items.0.unavailable_reason', null);
    }

    public function test_stories_of_stores_that_are_not_approved_are_hidden_but_platform_stories_stay(): void
    {
        $story = fn (?int $vendorId, string $caption) => Story::create([
            'vendor_id' => $vendorId, 'image' => 'stories/x.jpg', 'caption' => $caption, 'is_active' => true, 'expires_at' => now()->addDay(),
        ]);
        $story(null, 'قصة المنصة');
        $story($this->store()->id, 'قصة معتمد');
        $story($this->store('rejected')->id, 'قصة مرفوض');

        $captions = collect($this->getJson('/api/v1/stories')->assertOk()->json('data'))->pluck('caption');
        $this->assertEqualsCanonicalizing(['قصة المنصة', 'قصة معتمد'], $captions->all());
    }

    public function test_showcase_only_accepts_products_approved_by_the_admin(): void
    {
        $store = $this->store();
        $slot = ShowcaseSlot::create(['key' => 'home_top', 'name' => 'أعلى', 'price_per_day' => 0, 'min_products' => 1, 'max_products' => 5]);
        $pending = $this->product($store, ['admin_approved_at' => null]);

        $this->assertFalse(app(ShowcaseService::class)->eligibleProducts($store->id)->whereKey($pending->id)->exists());
        $this->expectException(ValidationException::class);
        app(ShowcaseService::class)->create($store->user, [
            'slot_id' => $slot->id, 'start_date' => today()->addDay()->toDateString(), 'end_date' => today()->addDay()->toDateString(),
            'title' => 'عرض', 'gradient_colors' => ['#000000', '#FFFFFF'], 'gradient_direction' => 'vertical', 'product_ids' => [$pending->id],
        ]);
    }

    public function test_home_showcase_reports_views_and_clicks_to_the_shared_counter(): void
    {
        $store = $this->store();
        $slot = ShowcaseSlot::create(['key' => 'home_top', 'name' => 'أعلى', 'price_per_day' => 0, 'min_products' => 1, 'max_products' => 5]);
        $showcase = Showcase::create([
            'slot_id' => $slot->id, 'seller_id' => $store->id, 'title' => 'عرض الصيف', 'gradient_colors' => ['#000000', '#FFFFFF'],
            'gradient_direction' => 'vertical', 'text_color' => 'light', 'start_date' => today(), 'end_date' => today()->addDay(), 'amount' => 0, 'status' => 'approved',
        ]);
        $showcase->products()->attach($this->product($store)->id, ['sort_order' => 0]);

        $this->get(route('home'))->assertOk()
            ->assertSee('data-showcase-id="'.$showcase->id.'"', false)
            ->assertSee('api\/v1\/showcases\/track', false);
        $this->postJson('/api/v1/showcases/track', ['events' => [['id' => $showcase->id, 'type' => 'impression'], ['id' => $showcase->id, 'type' => 'click']]])->assertNoContent();
        $this->assertSame([1, 1], [(int) $showcase->fresh()->impressions, (int) $showcase->fresh()->clicks]);
    }

    public function test_search_is_shared_by_web_and_app_with_store_category_and_relevance(): void
    {
        $store = $this->store('approved', 'متجر الياسمين');
        $exact = $this->product($store, ['name' => 'عطر', 'created_at' => now()->subDays(3)]);
        $contains = $this->product($store, ['name' => 'زجاجة عطر فاخرة']);
        $other = $this->product($this->store('approved', 'متجر آخر'), ['name' => 'حقيبة', 'category_id' => Category::create(['name' => 'حقائب', 'slug' => 'bags'])->id]);

        // الأكثر صلة أولاً: الاسم المطابق قبل الأحدث
        $this->getJson('/api/v1/search?q=عطر')
            ->assertOk()->assertJsonPath('data.0.id', $exact->id)->assertJsonPath('data.1.id', $contains->id);
        $this->getJson('/api/v1/search?q=عطر&per_page=0')->assertOk()->assertJsonPath('meta.per_page', 1);

        $this->get(route('search', ['q' => 'الياسمين']))->assertOk()->assertSee('زجاجة عطر فاخرة')->assertDontSee('حقيبة');
        $this->get(route('search', ['category' => 'fashion']))->assertOk()->assertSee('زجاجة عطر فاخرة')->assertDontSee('حقيبة');
        $this->getJson('/api/v1/search?category=fashion')->assertOk()->assertJsonCount(2, 'data');
        $this->assertNotNull($other);
    }

    public function test_followed_store_counts_only_products_visitors_can_see(): void
    {
        $store = $this->store();
        $this->product($store);
        $this->product($store, ['admin_approved_at' => null]);
        $this->product($store, ['status' => 'draft']);
        $customer = User::factory()->create(['role' => 'customer']);
        $store->followers()->create(['user_id' => $customer->id]);

        $this->actingAs($customer, 'sanctum')->getJson('/api/v1/profile/followed-stores')
            ->assertOk()->assertJsonPath('data.0.products_count', 1);
    }

    public function test_new_category_without_translation_shows_its_own_name(): void
    {
        $category = Category::create(['name' => 'قسم جديد تماماً', 'slug' => 'brand-new', 'is_active' => true]);

        $this->assertSame('قسم جديد تماماً', $category->translatedName('en'));
        $this->getJson('/api/v1/categories')->assertOk()->assertJsonFragment(['name_en' => 'قسم جديد تماماً']);
        $this->get(route('categories.show', $category))->assertOk()->assertDontSee('categories.قسم');
    }

    public function test_double_submitted_web_review_gives_a_message_not_an_error(): void
    {
        $store = $this->store();
        $product = $this->product($store);
        $customer = User::factory()->create(['role' => 'customer']);
        $order = Order::create([
            'order_number' => 'TS-'.strtoupper(Str::random(6)), 'user_id' => $customer->id, 'status' => 'delivered', 'payment_status' => 'paid',
            'subtotal' => 10000, 'shipping_fee' => 0, 'discount_amount' => 0, 'total' => 10000,
            'shipping_name' => 'زبون', 'shipping_phone' => '0999999999', 'shipping_address' => 'دمشق',
        ]);
        $item = OrderItem::create([
            'order_id' => $order->id, 'product_id' => $product->id, 'vendor_id' => $store->id, 'product_name' => $product->name,
            'quantity' => 1, 'unit_price' => 10000, 'subtotal' => 10000, 'status' => 'delivered',
        ]);

        $this->actingAs($customer)->post(route('customer.reviews.store', $item), ['rating' => 5])->assertSessionHas('success');
        $this->actingAs($customer)->post(route('customer.reviews.store', $item), ['rating' => 4])
            ->assertRedirect()->assertSessionHas('error');
        $this->assertSame(1, Review::count());
    }
}
