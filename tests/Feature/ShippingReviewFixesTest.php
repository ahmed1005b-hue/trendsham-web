<?php

namespace Tests\Feature;

use App\Console\Commands\RemindLateParcels;
use App\Models\AppNotification;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\Shipment;
use App\Models\StoreShippingSetting;
use App\Models\User;
use App\Services\SellerOrderService;
use App\Services\SellerParcelSearch;
use App\Services\StaffOrderSearch;
use App\Shipping\SelfDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * مراجعة قسم الشحن: البائع يسجّل رفض طرد يوصله بنفسه (وأجرته له)، «جاهز للاستلام» للاستلام من المحل،
 * شرط التوصيل الخاص يحسب طرود شركة الشحن فقط، «متأخر» يحترم مدة التجهيز، وموعد الوصول للزبون.
 */
class ShippingReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $sellerUser;

    private SellerProfile $store;

    private Product $product;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sellerUser = User::factory()->create(['role' => 'seller']);
        $this->store = SellerProfile::create(['user_id' => $this->sellerUser->id, 'store_name' => 'متجر الورد', 'status' => 'approved', 'commission_rate' => 10]);
        StoreShippingSetting::create([
            'seller_profile_id' => $this->store->id, 'mode' => 'self', 'prep_days' => 1, 'delivery_days' => 1,
            'allow_pickup' => true, 'pickup_address' => 'دمشق، شارع الحمرا',
        ]);
        $this->product = Product::create([
            'vendor_id' => $this->store->id, 'category_id' => Category::create(['name' => 'قسم', 'slug' => 'c-'.Str::random(5)])->id,
            'name' => 'منتج', 'slug' => 'p-'.Str::random(6), 'sku' => 'S-'.Str::random(8), 'price' => 10000,
            'stock_quantity' => 8, 'status' => 'active', 'admin_approved_at' => now(),
        ]);
        $this->customer = User::factory()->create(['role' => 'customer']);
    }

    private function order(string $status, string $mode, int $shippingCost = 2000, int $daysAgo = 0): Order
    {
        $order = Order::create([
            'order_number' => 'TS-'.strtoupper(Str::random(6)), 'user_id' => $this->customer->id,
            'status' => $status, 'payment_status' => 'unpaid',
            'subtotal' => 10000, 'shipping_fee' => $shippingCost, 'discount_amount' => 0, 'total' => 10000 + $shippingCost,
            'shipping_name' => 'سارة', 'shipping_phone' => '0933111222', 'shipping_address' => 'دمشق',
        ]);
        OrderItem::create([
            'order_id' => $order->id, 'product_id' => $this->product->id, 'vendor_id' => $this->store->id,
            'product_name' => 'منتج', 'unit_price' => 10000, 'quantity' => 1, 'subtotal' => 10000,
        ]);
        Payment::create(['order_id' => $order->id, 'method' => 'cash_on_delivery', 'status' => 'pending', 'amount' => 10000 + $shippingCost]);
        Shipment::create([
            'order_id' => $order->id, 'seller_profile_id' => $this->store->id, 'status' => $status, 'delivery_mode' => $mode,
            'shipping_fee' => $shippingCost, 'shipping_cost' => $shippingCost, 'cod_amount' => 10000 + $shippingCost,
        ]);
        if ($daysAgo > 0) {
            Order::whereKey($order->id)->update(['created_at' => now()->subDays($daysAgo)]);
        }

        return $order->fresh();
    }

    private function parcel(Order $order): Shipment
    {
        return $order->shipments()->firstOrFail();
    }

    public function test_the_seller_records_a_refused_self_delivery_and_is_paid_for_the_trip(): void
    {
        $order = $this->order('shipped', 'self');

        $this->actingAs($this->sellerUser)->post(route('seller.orders.refused', $order))->assertSessionHas('success');

        $parcel = $this->parcel($order);
        $this->assertSame('cancelled', $parcel->status);
        $this->assertNotNull($parcel->refused_at);
        $this->assertSame(9, $this->product->fresh()->stock_quantity, 'الكمية عادت للمخزون');
        $this->assertSame(2000, (int) $this->customer->fresh()->shipping_debt, 'أجرة التوصيل دين على الزبون');
        $this->assertTrue($this->customer->fresh()->cod_blocked_until->isFuture());
        $this->assertSame(2000, (int) $this->store->walletOrCreate()->fresh()->balance, 'أجرة التوصيل للبائع الذي وصّل');

        $this->actingAs($this->sellerUser)->post(route('seller.orders.refused', $order))->assertSessionHas('error');
        $this->assertSame(2000, (int) $this->store->walletOrCreate()->fresh()->balance, 'لا تُدفع مرتين');
    }

    public function test_courier_and_unshipped_parcels_cannot_be_refused_by_the_seller(): void
    {
        $courier = $this->order('shipped', 'platform');
        $this->actingAs($this->sellerUser, 'sanctum')->postJson("/api/v1/seller/orders/{$courier->id}/refused")
            ->assertStatus(422)->assertJsonPath('message', SellerOrderService::REFUSAL_BY_PLATFORM);

        $preparing = $this->order('processing', 'self');
        $this->actingAs($this->sellerUser, 'sanctum')->postJson("/api/v1/seller/orders/{$preparing->id}/refused")
            ->assertStatus(422)->assertJsonPath('message', SellerOrderService::REFUSAL_NOT_SHIPPED);

        $this->assertSame('shipped', $this->parcel($courier)->status);
        $this->assertSame('processing', $this->parcel($preparing)->status);
    }

    public function test_a_pickup_parcel_reads_ready_for_pickup_and_a_no_show_is_recorded(): void
    {
        $order = $this->order('processing', 'pickup', 0);

        $this->actingAs($this->sellerUser, 'sanctum')->getJson("/api/v1/seller/orders/{$order->id}")
            ->assertJsonPath('parcel.next_status_labels.shipped', Shipment::PICKUP_READY);
        $this->actingAs($this->sellerUser, 'sanctum')->putJson("/api/v1/seller/orders/{$order->id}/status", ['status' => 'shipped'])->assertOk();

        $notice = AppNotification::where('user_id', $this->customer->id)->where('type', 'shipment_updated')->latest('id')->firstOrFail();
        $this->assertStringContainsString(Shipment::PICKUP_READY, $notice->body);
        $this->assertStringContainsString('شارع الحمرا', $notice->body);
        $this->actingAs($this->customer, 'sanctum')->getJson("/api/v1/orders/{$order->id}")
            ->assertJsonPath('data.shipments.0.status_label', Shipment::PICKUP_READY)
            ->assertJsonPath('data.shipments.0.pickup_address', 'دمشق، شارع الحمرا');

        $this->actingAs($this->sellerUser, 'sanctum')->postJson("/api/v1/seller/orders/{$order->id}/refused")->assertOk();

        $this->assertSame('cancelled', $this->parcel($order)->status);
        $this->assertSame(0, (int) $this->customer->fresh()->shipping_debt);
        $this->assertSame(0, (int) $this->store->walletOrCreate()->fresh()->balance, 'لا أجرة توصيل للاستلام من المحل');
        $this->assertTrue(AppNotification::where('user_id', $this->customer->id)->where('type', 'order_refused')
            ->where('body', 'like', '%لم تحضر%')->exists());
    }

    public function test_self_delivery_unlocks_only_with_courier_deliveries(): void
    {
        $this->order('delivered', 'pickup', 0);
        $this->order('delivered', 'self');
        $this->order('delivered', 'platform');

        $this->assertSame(1, app(SelfDelivery::class)->status($this->store)['delivered']);
    }

    public function test_late_respects_the_store_preparation_days(): void
    {
        $this->store->shippingSetting()->update(['prep_days' => 5]);
        $withinPrep = $this->order('processing', 'platform', 2000, 4);

        $this->artisan('sellers:remind-late-parcels')->assertSuccessful();
        $this->assertSame(0, AppNotification::where('type', RemindLateParcels::TYPE)->count());
        $this->assertSame(0, app(SellerParcelSearch::class)->query($this->store, ['view' => 'late'])->count());
        $this->assertSame(0, app(StaffOrderSearch::class)->late(Order::query())->count());

        Order::whereKey($withinPrep->id)->update(['created_at' => now()->subDays(6)]);

        $this->artisan('sellers:remind-late-parcels')->assertSuccessful();
        $this->assertStringContainsString('5', AppNotification::where('type', RemindLateParcels::TYPE)->sole()->body);
        $this->assertSame(1, app(SellerParcelSearch::class)->query($this->store, ['view' => 'late'])->count());
        $this->assertSame([$withinPrep->id], app(StaffOrderSearch::class)->late(Order::query())->pluck('id')->all());
    }

    public function test_the_customer_sees_the_expected_arrival(): void
    {
        $order = $this->order('processing', 'platform');

        // تجهيز يوم + 2 إلى 4 أيام لشركة الشحن
        $this->actingAs($this->customer, 'sanctum')->getJson("/api/v1/orders/{$order->id}")
            ->assertJsonPath('data.shipments.0.expected_from', $order->created_at->copy()->startOfDay()->addDays(3)->toJSON())
            ->assertJsonPath('data.shipments.0.expected_to', $order->created_at->copy()->startOfDay()->addDays(5)->toJSON());
        $this->actingAs($this->customer)->get(route('customer.orders.show', $order))
            ->assertOk()->assertSee('الوصول المتوقع');

        $this->parcel($order)->update(['status' => 'delivered']);
        $this->actingAs($this->customer, 'sanctum')->getJson("/api/v1/orders/{$order->id}")
            ->assertJsonPath('data.shipments.0.expected_label', null);
    }
}
