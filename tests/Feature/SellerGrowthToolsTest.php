<?php

namespace Tests\Feature;

use App\Console\Commands\RemindReviews;
use App\Coupons\Models\CouponCampaign;
use App\Coupons\Models\CustomerCoupon;
use App\Models\AppNotification;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Favorite;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Review;
use App\Models\SellerProfile;
use App\Models\Shipment;
use App\Models\User;
use App\Services\SellerInsights;
use App\Support\SearchLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** أدوات نمو البائع: البحث، توقع نفاد البضاعة، خصم المهتمين، بطاقة الشكر، وتذكير التقييم. */
class SellerGrowthToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private SellerProfile $store;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seller = User::factory()->create(['role' => 'seller', 'status' => 'active']);
        $this->store = SellerProfile::create([
            'user_id' => $this->seller->id, 'store_name' => 'Nova', 'status' => 'approved', 'identity_verified_at' => now(),
        ]);
        $this->category = Category::create(['name' => 'أحذية', 'slug' => 'shoes']);
    }

    private function product(string $name, int $stock = 10, ?SellerProfile $store = null): Product
    {
        return Product::create([
            'vendor_id' => ($store ?? $this->store)->id, 'category_id' => $this->category->id, 'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(4), 'sku' => 'S-'.Str::random(6), 'price' => 5000000,
            'stock_quantity' => $stock, 'status' => 'active', 'admin_approved_at' => now(),
        ]);
    }

    private function customer(): User
    {
        return User::factory()->create(['role' => 'customer', 'status' => 'active']);
    }

    private function order(User $customer, Product $product, int $qty = 1, string $status = 'delivered', int $daysAgo = 1): Order
    {
        $order = Order::create([
            'order_number' => 'TS-'.strtoupper(Str::random(6)), 'user_id' => $customer->id,
            'status' => $status, 'payment_status' => 'paid',
            'subtotal' => 10000, 'shipping_fee' => 0, 'discount_amount' => 0, 'total' => 10000,
            'shipping_name' => 'سارة أحمد', 'shipping_phone' => '0999999999', 'shipping_address' => 'دمشق',
        ]);
        OrderItem::create([
            'order_id' => $order->id, 'product_id' => $product->id, 'vendor_id' => $product->vendor_id,
            'product_name' => $product->name, 'unit_price' => 10000, 'quantity' => $qty, 'subtotal' => 10000 * $qty,
        ]);
        Order::whereKey($order->id)->update(['created_at' => now()->subDays($daysAgo)]);

        return $order;
    }

    public function test_searches_are_counted_and_shown_to_the_seller(): void
    {
        $this->product('حذاء رياضي أبيض');

        $this->get(route('search', ['q' => 'حذاء رياضي']))->assertOk();
        $this->get(route('search', ['q' => '  حذاء   رياضي ']))->assertOk();
        $this->getJson('/api/v1/search?q=شنتة جلد')->assertOk();
        $this->get(route('search', ['q' => 'حذاء رياضي', 'page' => 2]))->assertOk();   // الصفحة التانية ما بتنحسب
        $this->get(route('search', ['q' => 'x']))->assertOk();                          // أقصر من حرفين

        $this->assertSame(2, (int) DB::table('search_logs')->where('term', 'حذاء رياضي')->value('searches'));
        $this->assertSame(0, (int) DB::table('search_logs')->where('term', 'حذاء رياضي')->value('empty_searches'));
        $this->assertSame(1, (int) DB::table('search_logs')->where('term', 'شنتة جلد')->value('empty_searches'));
        $this->assertSame(2, DB::table('search_logs')->count());

        $this->actingAs($this->seller)->get(route('seller.insights'))->assertOk()
            ->assertSee('حذاء رياضي')->assertSee('عندك 1')
            ->assertSee('شنتة جلد');
    }

    public function test_search_log_normalizes_terms(): void
    {
        $this->assertSame('abc def', SearchLog::normalize("  ABC \n def "));
        $this->assertNull(SearchLog::normalize(' a '));
        $this->assertSame(100, mb_strlen(SearchLog::normalize(str_repeat('ب', 150))));
    }

    public function test_products_running_out_are_predicted_from_recent_sales(): void
    {
        $fast = $this->product('سريع', stock: 5);      // 30 بالشهر = 1 باليوم → 5 أيام
        $slow = $this->product('بطيء', stock: 100);    // 3 بالشهر → 1000 يوم: ما بيظهر
        $gone = $this->product('خلصان', stock: 0);
        $old = $this->product('قديم', stock: 1);       // مبيعاته أقدم من شهر
        $buyer = $this->customer();
        $this->order($buyer, $fast, 30);
        $this->order($buyer, $slow, 3);
        $this->order($buyer, $gone, 2);
        $this->order($buyer, $old, 50, daysAgo: 40);
        $this->order($buyer, $fast, 100, status: 'cancelled');   // الملغى ما بينحسب

        $rows = collect(app(SellerInsights::class)->runningOut($this->store))->keyBy('name');

        $this->assertSame(['خلصان', 'سريع'], $rows->keys()->all());
        $this->assertSame(0, $rows['خلصان']['days_left']);
        $this->assertSame(5, $rows['سريع']['days_left']);
        $this->assertSame(30, $rows['سريع']['sold']);

        $this->actingAs($this->seller)->get(route('seller.insights'))->assertOk()
            ->assertSee('بتخلص بعد 5 يوم تقريباً')->assertSee('خلصت');
    }

    public function test_seller_sends_a_discount_to_interested_customers_only(): void
    {
        $product = $this->product('ساعة');
        $other = $this->product('غيرها');
        $fan = $this->customer();
        $carter = $this->customer();
        $both = $this->customer();
        $buyer = $this->customer();
        Favorite::create(['user_id' => $fan->id, 'product_id' => $product->id]);
        CartItem::create(['user_id' => $carter->id, 'product_id' => $product->id, 'quantity' => 1, 'unit_price' => 5000000]);
        Favorite::create(['user_id' => $both->id, 'product_id' => $product->id]);
        CartItem::create(['user_id' => $both->id, 'product_id' => $product->id, 'quantity' => 1, 'unit_price' => 5000000]);
        Favorite::create(['user_id' => $buyer->id, 'product_id' => $product->id]);
        $this->order($buyer, $product);                                    // اشترى: ما بيوصله

        $this->actingAs($this->seller)->get(route('seller.insights'))->assertOk()
            ->assertSee('3 شخص مهتم')->assertDontSee('غيرها');

        $this->actingAs($this->seller)->post(route('seller.insights.discount', $product), ['percent' => 15, 'days' => 3])
            ->assertSessionHas('success', 'وصل الخصم لـ 3 زبون مهتم.');

        $campaign = CouponCampaign::where('trigger', 'interested')->sole();
        $this->assertSame('specific', $campaign->audience);
        $this->assertSame(15, $campaign->value);
        $this->assertSame([$product->id], $campaign->targetIds('product'));
        $this->assertEqualsCanonicalizing([$fan->id, $carter->id, $both->id], CustomerCoupon::where('campaign_id', $campaign->id)->pluck('user_id')->all());
        $this->assertSame(3, AppNotification::where('type', 'coupon_received')->count());

        // ما بيظهر بصفحة المتجر، وما بيتعدّل
        $this->get(route('stores.show', $this->store))->assertDontSee('خصم خاص على ساعة');
        $this->actingAs($this->seller)->get(route('seller.coupons.edit', $campaign))->assertForbidden();
        $this->actingAs($this->seller)->get(route('seller.coupons.index'))->assertSee('للمهتمين بالمنتج');

        // مرة كل أسبوع لنفس المنتج
        $this->actingAs($this->seller)->post(route('seller.insights.discount', $product), ['percent' => 10, 'days' => 1])
            ->assertSessionHas('error');
        $this->assertSame(1, CouponCampaign::where('trigger', 'interested')->count());
    }

    public function test_interested_discount_is_validated_and_limited_to_own_products(): void
    {
        $product = $this->product('ساعة');
        $foreign = $this->product('لغيري', store: SellerProfile::create([
            'user_id' => User::factory()->create(['role' => 'seller'])->id, 'store_name' => 'X', 'status' => 'approved',
        ]));

        $this->actingAs($this->seller)->post(route('seller.insights.discount', $product), ['percent' => 60, 'days' => 3])
            ->assertSessionHasErrors('percent');
        $this->actingAs($this->seller)->post(route('seller.insights.discount', $foreign), ['percent' => 10, 'days' => 3])
            ->assertNotFound();
        $this->actingAs($this->seller)->post(route('seller.insights.discount', $product), ['percent' => 10, 'days' => 3])
            ->assertSessionHas('error', 'ما في حدا مهتم بهالمنتج حالياً.');
    }

    public function test_thank_you_card_sends_a_coupon_and_prints(): void
    {
        $customer = $this->customer();
        $order = $this->order($customer, $this->product('كوب'));

        $this->actingAs($this->seller)->post(route('seller.orders.thank-you-card.store', $order), ['percent' => 10])
            ->assertRedirect(route('seller.orders.thank-you-card', $order));
        $this->actingAs($this->seller)->post(route('seller.orders.thank-you-card.store', $order), ['percent' => 10]);

        $campaign = CouponCampaign::where('trigger', 'thank_you')->sole();
        $this->assertSame('all', $campaign->scope);
        $this->assertSame(1, CustomerCoupon::where('campaign_id', $campaign->id)->where('user_id', $customer->id)->count());

        $pdf = $this->actingAs($this->seller)->get(route('seller.orders.thank-you-card', $order))->assertOk();
        $this->assertStringStartsWith('application/pdf', $pdf->headers->get('Content-Type'));

        $this->actingAs($this->seller)->post(route('seller.orders.thank-you-card.store', $order), ['percent' => 0])
            ->assertRedirect(route('seller.orders.thank-you-card', $order));
        $this->actingAs($this->seller)->post(route('seller.orders.thank-you-card.store', $order), ['percent' => 33])
            ->assertSessionHasErrors('percent');
        $this->assertSame(1, CouponCampaign::count());

        $this->actingAs($this->seller)->get(route('seller.orders.show', $order))->assertOk()->assertSee('data-thank-you-card', false);
    }

    public function test_another_seller_cannot_print_the_card(): void
    {
        $order = $this->order($this->customer(), $this->product('كوب'));
        $stranger = User::factory()->create(['role' => 'seller', 'status' => 'active']);
        SellerProfile::create(['user_id' => $stranger->id, 'store_name' => 'Y', 'status' => 'approved']);

        $this->actingAs($stranger)->get(route('seller.orders.thank-you-card', $order))->assertForbidden();
        $this->actingAs($stranger)->post(route('seller.orders.thank-you-card.store', $order), ['percent' => 10])->assertForbidden();
    }

    public function test_customers_are_reminded_once_to_review_delivered_parcels(): void
    {
        $customer = $this->customer();
        $reviewed = $this->customer();
        $product = $this->product('شال');
        $due = $this->order($customer, $product);
        $done = $this->order($reviewed, $product);
        $fresh = $this->order($this->customer(), $product);
        Review::create(['product_id' => $product->id, 'user_id' => $reviewed->id, 'order_item_id' => $done->items()->value('id'), 'rating' => 5]);
        foreach ([[$due, 3], [$done, 3], [$fresh, 1]] as [$order, $days]) {
            Shipment::create(['order_id' => $order->id, 'seller_profile_id' => $this->store->id, 'status' => 'delivered', 'shipping_fee' => 0,
                'delivered_at' => now()->subDays($days)]);
        }

        $this->artisan('reviews:remind')->assertSuccessful();
        $this->artisan('reviews:remind')->assertSuccessful();

        $sent = AppNotification::where('type', RemindReviews::TYPE)->get();
        $this->assertSame([$customer->id], $sent->pluck('user_id')->all());
        $this->assertStringContainsString('شال', $sent->first()->body);
        $this->assertSame(['screen' => 'order', 'id' => $due->id], $sent->first()->target);
        $this->assertSame(2, Shipment::whereNotNull('review_reminded_at')->count());
    }

    public function test_app_api_mirrors_the_website(): void
    {
        $product = $this->product('ساعة', stock: 2);
        $fan = $this->customer();
        Favorite::create(['user_id' => $fan->id, 'product_id' => $product->id]);
        $order = $this->order($this->customer(), $product, 30);
        DB::table('search_logs')->insert(['term' => 'ساعة ذهب', 'day' => now()->toDateString(), 'searches' => 4, 'empty_searches' => 4]);
        Sanctum::actingAs($this->seller);

        $this->getJson('/api/v1/seller/insights')->assertOk()
            ->assertJsonPath('searches.missing.0.term', 'ساعة ذهب')
            ->assertJsonPath('running_out.0.days_left', 2)
            ->assertJsonPath('interested.0.people', 1)
            ->assertJsonPath('interested.0.price', 50000);

        $this->postJson("/api/v1/seller/insights/products/{$product->id}/discount", ['percent' => 10, 'days' => 3])
            ->assertOk()->assertJsonPath('sent', 1);
        $this->postJson("/api/v1/seller/insights/products/{$product->id}/discount", ['percent' => 10, 'days' => 3])
            ->assertStatus(422);

        $this->postJson("/api/v1/seller/orders/{$order->id}/thank-you-card", ['percent' => 5])
            ->assertOk()->assertJsonPath('coupon_sent', true);
        $pdf = $this->get("/api/v1/seller/orders/{$order->id}/thank-you-card")->assertOk();
        $this->assertStringStartsWith('application/pdf', $pdf->headers->get('Content-Type'));

        $campaign = CouponCampaign::where('trigger', 'interested')->sole();
        $this->getJson('/api/v1/seller/coupons/'.$campaign->id)->assertOk()->assertJsonPath('data.is_editable', false);
        $this->putJson('/api/v1/seller/coupons/'.$campaign->id, ['ends_at' => now()->addDays(9)->toDateString(), 'total_limit' => 5])
            ->assertForbidden();
    }
}
