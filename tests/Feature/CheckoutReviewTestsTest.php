<?php

namespace Tests\Feature;

use App\Coupons\Models\CouponCampaign;
use App\Models\CartItem;
use App\Models\PlatformSetting;
use App\Models\ProductVariant;
use App\Models\ShippingCenter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\SellerCoupons\SellerCouponTestHelpers;
use Tests\TestCase;

/**
 * اختبارات إصلاحات الدفع الأخيرة (الموقع والتطبيق): كمية بنود السلة في فحص كوبون الهدية،
 * ترتيب الكوبون التلقائي بأجرة طريقة الاستلام المختارة، الخصم بالقروش في ملخص التطبيق،
 * وقفل المنتجات بترتيب المعرّف. المبالغ بالقروش (×100).
 */
class CheckoutReviewTestsTest extends TestCase
{
    use RefreshDatabase, SellerCouponTestHelpers;

    private const API_PAYLOAD = [
        'shipping_name' => 'زبون', 'shipping_phone' => '0999999999', 'shipping_address' => 'دمشق',
        'payment_method' => 'cash_on_delivery', 'cod_confirmed' => true,
    ];

    private function giftCampaign($seller, $buy, $gift): CouponCampaign
    {
        return $this->campaign($seller, ['type' => 'gift', 'value' => 0, 'buy_product_id' => $buy->id, 'gift_product_id' => $gift->id]);
    }

    /** طلب من التطبيق؛ $couponId: null = أفضل كوبون تلقائياً */
    private function apiCheckout(User $user, array $extra = []): TestResponse
    {
        return $this->actingAs($user, 'sanctum')->postJson('/api/v1/checkout', $extra + self::API_PAYLOAD);
    }

    // ===== 1) كوبون الهدية يرى كمية البند الفعلية =====

    public function test_gift_coupon_with_enough_stock_passes_at_order_time_with_quantity_above_one_on_the_website(): void
    {
        $seller = $this->seller();
        $buy = $this->product($seller, 10_000_000, stock: 10);
        $gift = $this->product($seller, 500_000, stock: 3);
        $user = $this->customer();
        $coupon = $this->walletCoupon($this->giftCampaign($seller, $buy, $gift), $user);
        $this->cartLine($user, $buy, 2);
        $this->cartLine($user, $gift, 2); // 3 - 2 = 1 تبقى للهدية

        $order = $this->checkout($user, $coupon->id);

        $this->assertNotNull($order);
        $this->assertSame($coupon->id, $order->customer_coupon_id);
        $this->assertSame(1, $order->items->where('is_gift', true)->count());
        $this->assertSame(2, (int) $order->items->firstWhere(fn ($item) => ! $item->is_gift && $item->product_id === $gift->id)->quantity);
        $this->assertSame(0, (int) $gift->fresh()->stock_quantity);
        $this->assertSame(8, (int) $buy->fresh()->stock_quantity);
        $this->assertSame('used', $coupon->fresh()->status);
    }

    public function test_gift_coupon_with_enough_stock_passes_at_order_time_with_quantity_above_one_in_the_app(): void
    {
        $seller = $this->seller();
        $buy = $this->product($seller, 10_000_000, stock: 10);
        $gift = $this->product($seller, 500_000, stock: 3);
        $user = $this->customer();
        $coupon = $this->walletCoupon($this->giftCampaign($seller, $buy, $gift), $user);
        $this->cartLine($user, $buy, 2);
        $this->cartLine($user, $gift, 2);

        $this->apiCheckout($user, ['customer_coupon_id' => $coupon->id])->assertCreated();

        $order = $user->orders()->latest('id')->firstOrFail();
        $this->assertSame($coupon->id, $order->customer_coupon_id);
        $this->assertSame(1, $order->items->where('is_gift', true)->count());
        $this->assertSame(0, (int) $gift->fresh()->stock_quantity);
    }

    public function test_gift_already_taken_by_the_cart_quantity_is_not_offered_so_the_order_still_goes_through(): void
    {
        foreach (['web', 'app'] as $channel) {
            $seller = $this->seller();
            $buy = $this->product($seller, 10_000_000, stock: 10);
            $gift = $this->product($seller, 500_000, stock: 2);
            $user = $this->customer();
            $coupon = $this->walletCoupon($this->giftCampaign($seller, $buy, $gift), $user);
            $this->cartLine($user, $buy);
            $this->cartLine($user, $gift, 2); // السلة تأخذ كل المخزون: لا قطعة للهدية

            // الكوبون التلقائي لا يُطبَّق (لو عُدّ البند قطعة واحدة لفشل الطلب كله عند إضافة الهدية)
            if ($channel === 'web') {
                $this->checkout($user);
            } else {
                $this->apiCheckout($user)->assertCreated();
            }

            $order = $user->orders()->latest('id')->first();
            $this->assertNotNull($order, $channel);
            $this->assertNull($order->customer_coupon_id, $channel);
            $this->assertSame(0, $order->items->where('is_gift', true)->count(), $channel);
            $this->assertSame(0, (int) $gift->fresh()->stock_quantity, $channel);
            $this->assertSame('available', $coupon->fresh()->status, $channel);
        }
    }

    // ===== 2) صفحة الدفع ترتّب الكوبونات بأجرة الطريقة المختارة =====

    public function test_checkout_page_shows_the_coupon_that_is_charged_for_center_pickup(): void
    {
        PlatformSetting::current()->update(['shipping_parcel_fee' => 15000, 'shipping_home_extra' => 20000]);
        $seller = $this->seller();
        $product = $this->product($seller);
        $user = $this->customer();
        // للبيت: الشحن المجاني (350) أكبر من الخصم الثابت (250). للمركز: الخصم الثابت أكبر من الشحن (150)
        $this->walletCoupon($this->campaign($seller, ['type' => 'free_shipping', 'value' => 0, 'title' => 'عرض الشحن التجريبي']), $user);
        $fixed = $this->walletCoupon($this->campaign($seller, ['type' => 'fixed', 'value' => 25000, 'title' => 'عرض الخصم التجريبي']), $user);
        $this->cartLine($user, $product);

        // الكوبون المطبَّق يظهر أولاً بتوفيره ثم بطاقته
        $this->actingAs($user)->get(route('customer.checkout.show', ['delivery_method' => 'home']))->assertOk()
            ->assertSeeInOrder(['طبّقنا لك أفضل كوبون', '<strong>350 ل.س</strong>', 'عرض الشحن التجريبي'], false)
            ->assertDontSee('<strong>250 ل.س</strong>', false);

        // على أجرة المركز (150) الشحن المجاني يوفّر أقل، فيظهر الخصم الثابت (لا الشحن المجاني بتوفير 150)
        $this->actingAs($user)->get(route('customer.checkout.show', ['delivery_method' => 'center']))->assertOk()
            ->assertSeeInOrder(['طبّقنا لك أفضل كوبون', '<strong>250 ل.س</strong>', 'عرض الخصم التجريبي'], false)
            ->assertDontSee('<strong>150 ل.س</strong>', false)
            ->assertSee('- 250 ل.س', false);

        $pickupCenter = ShippingCenter::active()->firstOrFail();
        $this->actingAs($user)->post(route('customer.checkout.store'), [
            'shipping_name' => 'a', 'shipping_phone' => '0999999999', 'payment_method' => 'cash_on_delivery', 'cod_confirmed' => true,
            'delivery_method' => 'center', 'pickup_center_id' => $pickupCenter->id,
        ])->assertSessionHasNoErrors();

        $order = $user->orders()->latest('id')->firstOrFail();
        $this->assertSame('center', $order->delivery_method);
        $this->assertSame($fixed->id, $order->customer_coupon_id);
        $this->assertSame(25000, (int) $order->discount_amount);
        $this->assertSame(15000, (int) $order->shipping_fee);
        $this->assertSame(10_000_000 + 15000 - 25000, (int) $order->total);
    }

    // ===== 3) ملخص التطبيق يرسل الخصم بالقروش =====

    public function test_app_checkout_summary_sends_the_discount_with_cents(): void
    {
        $seller = $this->seller();
        $product = $this->product($seller, 10_000_000);
        $user = $this->customer();
        $coupon = $this->walletCoupon($this->campaign($seller, ['type' => 'fixed', 'value' => 12345]), $user); // 123.45 ل.س
        $this->cartLine($user, $product);

        $summary = $this->actingAs($user, 'sanctum')->getJson('/api/v1/checkout/summary')->assertOk()
            ->assertJsonPath('coupon.id', $coupon->id)
            ->assertJsonPath('discount', 123.45);
        $this->assertEqualsWithDelta(100_000 + $summary->json('shipping_fee') - 123.45, $summary->json('total'), 0.001);

        $this->apiCheckout($user)->assertCreated();
        $this->assertSame(12345, (int) $user->orders()->latest('id')->firstOrFail()->discount_amount);
    }

    // ===== 4) الأقفال بترتيب المعرّف =====

    /** منتجان بسيطان ومنتج بلونين، تُضاف للسلة من الأكبر معرّفاً للأصغر. */
    private function descendingCart(User $user, bool $viaApi): array
    {
        $seller = $this->seller();
        $first = $this->product($seller, 100_000, stock: 5);
        $second = $this->product($seller, 100_000, stock: 5);
        $withVariants = $this->product($seller, 100_000, stock: 6);
        $red = ProductVariant::create(['product_id' => $withVariants->id, 'color' => '#FF0000', 'size' => 'M', 'stock_quantity' => 3, 'is_active' => true]);
        $blue = ProductVariant::create(['product_id' => $withVariants->id, 'color' => '#0000FF', 'size' => 'M', 'stock_quantity' => 3, 'is_active' => true]);

        $add = function ($product, int $quantity, ?ProductVariant $variant = null) use ($user, $viaApi): void {
            if ($viaApi) {
                $this->actingAs($user, 'sanctum')->postJson('/api/v1/cart', array_filter([
                    'product_id' => $product->id, 'variant_id' => $variant?->id, 'quantity' => $quantity,
                ]))->assertSuccessful();

                return;
            }
            CartItem::create(['user_id' => $user->id, 'product_id' => $product->id, 'variant_id' => $variant?->id, 'quantity' => $quantity, 'unit_price' => $product->price]);
        };
        $add($withVariants, 1, $blue);
        $add($withVariants, 2, $red);
        $add($second, 2);
        $add($first, 3);

        $this->assertSame(
            [$withVariants->id, $withVariants->id, $second->id, $first->id],
            CartItem::where('user_id', $user->id)->orderBy('id')->pluck('product_id')->all(),
        );

        return [$first, $second, $withVariants, $red, $blue];
    }

    /**
     * أول قفل على كل جدول: كل البنود معاً ومرتبة بالمعرّف.
     *
     * @param  list<array{query: string}>  $queries
     */
    private function assertLocksSortedById(array $queries): void
    {
        foreach (['products', 'product_variants'] as $table) {
            $firstLock = collect($queries)->first(fn ($q) => str_contains($q['query'], 'for update')
                && preg_match('/from [`"]'.$table.'[`"]/', $q['query']));
            $this->assertNotNull($firstLock, "no lock on {$table}");
            $this->assertMatchesRegularExpression('/ in \(.+order by [`"]id[`"] asc for update/', $firstLock['query'], "first {$table} lock is not sorted by id");
        }
    }

    public function test_website_order_with_cart_added_in_descending_id_order_succeeds_and_locks_by_id(): void
    {
        $user = $this->customer();
        [$first, $second, $withVariants, $red, $blue] = $this->descendingCart($user, viaApi: false);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $order = $this->checkout($user);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertNotNull($order);
        $this->assertSame(4, $order->items->count());
        $this->assertSame([2, 3, 3], [(int) $first->fresh()->stock_quantity, (int) $second->fresh()->stock_quantity, (int) $withVariants->fresh()->stock_quantity]);
        $this->assertSame([1, 2], [(int) $red->fresh()->stock_quantity, (int) $blue->fresh()->stock_quantity]);
        $this->assertLocksSortedById($queries);
    }

    public function test_app_order_with_cart_added_in_descending_id_order_succeeds_and_locks_by_id(): void
    {
        $user = $this->customer();
        [$first, $second, $withVariants, $red, $blue] = $this->descendingCart($user, viaApi: true);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->apiCheckout($user)->assertCreated();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $order = $user->orders()->latest('id')->firstOrFail();
        $this->assertSame(4, $order->items->count());
        $this->assertSame([2, 3, 3], [(int) $first->fresh()->stock_quantity, (int) $second->fresh()->stock_quantity, (int) $withVariants->fresh()->stock_quantity]);
        $this->assertSame([1, 2], [(int) $red->fresh()->stock_quantity, (int) $blue->fresh()->stock_quantity]);
        $this->assertLocksSortedById($queries);
    }
}
