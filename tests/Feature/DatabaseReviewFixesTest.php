<?php

namespace Tests\Feature;

use App\Assistant\Models\AssistantFaq;
use App\Coupons\Models\CouponCampaign;
use App\Coupons\Models\CustomerCoupon;
use App\Http\Resources\ProductResource;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\DailyDeal;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\User;
use App\Services\DailyDealQuota;
use App\Services\SellerAccountService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * مراجعة قاعدة البيانات والنماذج وعروض اليوم: العرض القائم لا يختفي بعرض أحدث، سعر العرض لا يتجاوز سعر المنتج،
 * السلة تتسع للأسعار الكبيرة ولا تكرر البند، ورقم الطلب لا يتكرر.
 */
class DatabaseReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $sellerUser;

    private SellerProfile $store;

    private User $customer;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sellerUser = User::factory()->create(['role' => 'seller', 'status' => 'active']);
        $this->store = SellerProfile::create([
            'user_id' => $this->sellerUser->id, 'store_name' => 'متجر الشام', 'status' => 'approved', 'identity_verified_at' => now(),
        ]);
        $this->customer = User::factory()->create(['role' => 'customer', 'status' => 'active']);
        $this->category = Category::create(['name' => 'ملابس', 'slug' => 'clothes-'.Str::random(5), 'is_active' => true]);
    }

    private function product(array $attributes = []): Product
    {
        return Product::create($attributes + [
            'vendor_id' => $this->store->id, 'category_id' => $this->category->id, 'name' => 'قميص',
            'slug' => 'shirt-'.Str::random(6), 'description' => 'قميص قطن', 'sku' => 'SKU-'.Str::random(6),
            'price' => 10000, 'stock_quantity' => 10, 'status' => 'active', 'admin_approved_at' => now(),
        ]);
    }

    private function deal(Product $product, array $attributes = []): DailyDeal
    {
        return DailyDeal::create($attributes + [
            'product_id' => $product->id, 'discount_percentage' => 20, 'special_price' => null,
            'starts_at' => now()->subHour(), 'ends_at' => now()->addDay(), 'max_quantity' => 0, 'is_active' => true,
        ]);
    }

    public function test_a_running_deal_keeps_pricing_the_product_when_a_newer_upcoming_deal_exists(): void
    {
        $product = $this->product();
        $running = $this->deal($product);
        $this->deal($product, ['starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(4), 'discount_percentage' => 50]);

        $this->assertSame($running->id, $product->fresh()->activeDailyDeal?->id);
        $this->assertSame($running->id, Product::with('activeDailyDeal')->find($product->id)->activeDailyDeal?->id);
        $this->assertSame(8000, $product->fresh()->effective_price);
        $this->assertSame(8000, CartItem::currentPrices($product->fresh(), null)[0]);
        $this->getJson("/api/v1/products/{$product->id}")->assertOk()->assertJsonPath('data.effective_price', 80);
    }

    public function test_checkout_claims_quota_from_the_deal_that_set_the_price(): void
    {
        $product = $this->product();
        $soldOut = $this->deal($product, ['max_quantity' => 1, 'sold_quantity' => 1]);
        $running = $this->deal($product, ['max_quantity' => 5]);
        $item = CartItem::create([
            'user_id' => $this->customer->id, 'product_id' => $product->id, 'quantity' => 2,
            'unit_price' => 8000, 'original_unit_price' => 10000,
        ]);

        $claims = app(DailyDealQuota::class)->claim(collect([$item]));

        $this->assertSame([$item->id => $running->id], $claims);
        $this->assertSame(2, $running->fresh()->sold_quantity);
        $this->assertSame(1, $soldOut->fresh()->sold_quantity);
    }

    public function test_deals_overlap_only_when_their_periods_really_overlap_for_sellers_and_admins(): void
    {
        $product = $this->product();
        $this->deal($product, ['starts_at' => now()->addDays(10), 'ends_at' => now()->addDays(12)]);
        $payload = fn (int $from, int $to) => [
            'product_id' => $product->id, 'discount_percentage' => 10,
            'starts_at' => now()->addDays($from)->toDateTimeString(), 'ends_at' => now()->addDays($to)->toDateTimeString(),
        ];

        // فترة سابقة لا تتداخل: مسموحة (كانت تُرفض)
        $this->actingAs($this->sellerUser, 'sanctum')->postJson('/api/v1/seller/daily-deals', $payload(1, 5))->assertCreated();
        $this->actingAs($this->sellerUser, 'sanctum')->postJson('/api/v1/seller/daily-deals', $payload(4, 11))
            ->assertStatus(422)->assertJsonValidationErrors('starts_at');

        // الإدارة أيضاً لا تنشئ عرضاً متداخلاً (لم يكن عليها أي فحص)
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/daily-deals', $payload(11, 13))
            ->assertStatus(422)->assertJsonValidationErrors('starts_at');
        $this->actingAs($admin)->post(route('admin.daily-deals.store'), $payload(9, 11))->assertSessionHasErrors('starts_at');
        $this->assertSame(2, DailyDeal::where('product_id', $product->id)->count());
    }

    public function test_seller_deal_api_sends_prices_in_pounds(): void
    {
        $product = $this->product();
        $this->deal($product);

        $this->actingAs($this->sellerUser, 'sanctum')->getJson('/api/v1/seller/daily-deals')->assertOk()
            ->assertJsonPath('eligible_products.0.price', 100)
            ->assertJsonPath('deals.0.discounted_price', 80);
    }

    public function test_special_price_must_be_above_zero_and_below_the_product_price_everywhere(): void
    {
        $product = $this->product();
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $payload = fn (float $special) => [
            'product_id' => $product->id, 'discount_percentage' => 10, 'special_price' => $special,
            'starts_at' => now()->toDateTimeString(), 'ends_at' => now()->addDay()->toDateTimeString(),
        ];

        foreach ([0, 100, 150] as $special) {
            $this->actingAs($this->sellerUser, 'sanctum')->postJson('/api/v1/seller/daily-deals', $payload($special))
                ->assertStatus(422)->assertJsonValidationErrors('special_price');
            $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/daily-deals', $payload($special))
                ->assertStatus(422)->assertJsonValidationErrors('special_price');
            $this->actingAs($this->sellerUser)->post(route('seller.daily-deals.store'), $payload($special))->assertSessionHasErrors('special_price');
        }
        $this->assertSame(0, DailyDeal::count());

        $this->actingAs($this->sellerUser, 'sanctum')->postJson('/api/v1/seller/daily-deals', $payload(75))
            ->assertCreated()->assertJsonPath('deal.discounted_price', 75);
    }

    public function test_an_old_deal_priced_above_the_product_never_shows_or_charges_more_than_the_product(): void
    {
        $product = $this->product(['price' => 150000]);
        $this->deal($product, ['special_price' => 2000]);
        $zero = $this->product();
        $this->deal($zero, ['special_price' => 0, 'discount_percentage' => 10]);

        $this->assertSame(150000, $product->fresh()->effective_price);
        $this->getJson("/api/v1/products/{$product->id}")->assertOk()
            ->assertJsonPath('data.effective_price', 1500)
            ->assertJsonPath('data.active_daily_deal.discounted_price', 1500);
        // سعر خاص صفري لا يجعل المنتج مجانياً: تُطبّق نسبة الخصم
        $this->assertSame(9000, $zero->fresh()->effective_price);
        $this->assertSame(9000, CartItem::currentPrices($zero->fresh(), null)[0]);
    }

    public function test_the_single_public_deal_hides_products_not_visible_to_visitors(): void
    {
        $hidden = $this->product(['admin_approved_at' => null]);
        $this->deal($hidden);

        $this->getJson('/api/v1/daily-deal')->assertOk()->assertJsonPath('deal', null);
    }

    public function test_an_expensive_product_can_be_added_to_the_cart(): void
    {
        $product = $this->product(['price' => 5_000_000_000]);

        $this->actingAs($this->customer, 'sanctum')->postJson('/api/v1/cart', ['product_id' => $product->id])->assertSuccessful();

        $this->assertSame(5_000_000_000, (int) CartItem::where('product_id', $product->id)->value('unit_price'));
    }

    public function test_product_price_has_a_sane_maximum(): void
    {
        $request = Request::create('/', 'POST', ['price' => 2_000_000_000]);
        $validator = Validator::make($request->all(), Product::priceRules($request), Product::priceMessages());

        $this->assertTrue($validator->fails());
        $this->assertSame('أعلى سعر للمنتج مليار ل.س.', $validator->errors()->first('price'));
    }

    public function test_a_double_tap_does_not_create_two_cart_rows_on_the_app_or_the_website(): void
    {
        $product = $this->product();
        // طلب متزامن آخر يسبق هذا الطلب إلى الإدراج
        $raced = false;
        CartItem::creating(function (CartItem $item) use (&$raced) {
            if (! $raced) {
                $raced = true;
                DB::table('cart_items')->insert([
                    'user_id' => $item->user_id, 'product_id' => $item->product_id, 'quantity' => 1,
                    'unit_price' => 10000, 'original_unit_price' => 10000, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        $this->actingAs($this->customer, 'sanctum')->postJson('/api/v1/cart', ['product_id' => $product->id])->assertSuccessful();
        $this->assertSame(1, CartItem::where('product_id', $product->id)->count());
        $this->assertSame(2, (int) CartItem::where('product_id', $product->id)->value('quantity'));

        $other = $this->product();
        $raced = false;
        $this->actingAs($this->customer)->postJson(route('customer.cart.store'), ['product_id' => $other->id])->assertOk();
        $this->assertSame(1, CartItem::where('product_id', $other->id)->count());
        $this->assertSame(2, (int) CartItem::where('product_id', $other->id)->value('quantity'));
    }

    public function test_order_numbers_retry_until_unused(): void
    {
        $taken = 'TS-'.now()->format('Ymd').'-AAAAAA';
        Order::create([
            'order_number' => $taken, 'user_id' => $this->customer->id, 'status' => 'pending', 'payment_status' => 'unpaid',
            'subtotal' => 100, 'shipping_fee' => 0, 'discount_amount' => 0, 'total' => 100,
            'shipping_name' => 'سارة', 'shipping_phone' => '0999999999', 'shipping_address' => 'دمشق',
        ]);
        Str::createRandomStringsUsingSequence(['aaaaaa', 'bbbbbb']);

        try {
            $this->assertSame('TS-'.now()->format('Ymd').'-BBBBBB', Order::generateOrderNumber());
        } finally {
            Str::createRandomStringsNormally();
        }
    }

    public function test_product_lists_load_deals_and_ratings_in_a_fixed_number_of_queries(): void
    {
        $products = collect(range(1, 6))->map(fn () => $this->product());
        $this->deal($products->first());
        $list = Product::whereKey($products->pluck('id'))->get();

        DB::enableQueryLog();
        $data = ProductResource::collection($list)->resolve(Request::create('/'));
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(3, $queries);
        $this->assertCount(6, $data);
        $this->assertSame(80, collect($data)->firstWhere('id', $products->first()->id)['effective_price']);
    }

    public function test_a_store_that_issued_coupons_cannot_be_hard_deleted(): void
    {
        $campaign = CouponCampaign::create([
            'funder' => 'seller', 'seller_profile_id' => $this->store->id, 'title' => 'خصم الشتاء',
            'type' => 'percentage', 'value' => 10, 'scope' => 'all', 'audience' => 'all_customers', 'status' => 'active',
        ]);
        CustomerCoupon::create(['campaign_id' => $campaign->id, 'user_id' => $this->customer->id, 'status' => 'available', 'source' => 'collect']);

        $this->assertSame('وزّع كوبونات على العملاء', app(SellerAccountService::class)->deletionBlocker($this->store));
        $this->expectException(\DomainException::class);
        app(SellerAccountService::class)->delete($this->store);
    }

    public function test_payment_amount_is_read_as_integer_minor_units(): void
    {
        $order = Order::create([
            'order_number' => 'TS-'.Str::random(6), 'user_id' => $this->customer->id, 'status' => 'pending', 'payment_status' => 'unpaid',
            'subtotal' => 11500, 'shipping_fee' => 0, 'discount_amount' => 0, 'total' => 11500,
            'shipping_name' => 'سارة', 'shipping_phone' => '0999999999', 'shipping_address' => 'دمشق',
        ]);
        $payment = Payment::create(['order_id' => $order->id, 'method' => 'card', 'status' => 'pending', 'amount' => 11500, 'reference' => (string) Str::uuid()]);

        $this->assertSame(11500, $payment->fresh()->amount);
    }

    public function test_seeding_reads_admin_credentials_from_config_and_seeds_assistant_answers(): void
    {
        config(['security.seed_admin' => ['phone' => '0911111111', 'email' => 'owner@example.test', 'password' => 'Secret-Pass-123']]);

        $this->seed(DatabaseSeeder::class);

        $admin = User::where('email', 'owner@example.test')->sole();
        $this->assertSame('admin', $admin->role);
        $this->assertTrue(Hash::check('Secret-Pass-123', $admin->password));
        $this->assertFalse(Hash::check('Admin@12345', $admin->password));
        $this->assertGreaterThan(0, AssistantFaq::count());
    }
}
