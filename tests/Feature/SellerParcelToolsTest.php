<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\Shipment;
use App\Models\User;
use App\Services\SellerOrderService;
use App\Shipping\DeliveryProof;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * أدوات البائع لطروده (الموقع والتطبيق): تسليم شركة الشحن للمنصة، سبب الإلغاء،
 * قائمة بصف لكل طرد بحالته هو مع البحث والأقسام، ومبلغ طرده وحده.
 */
class SellerParcelToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $roseUser;

    private SellerProfile $roses;

    private SellerProfile $shoes;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->roseUser = User::factory()->create(['role' => 'seller']);
        $this->roses = SellerProfile::create(['user_id' => $this->roseUser->id, 'store_name' => 'متجر الورد', 'status' => 'approved', 'commission_rate' => 10]);
        $shoesUser = User::factory()->create(['role' => 'seller']);
        $this->shoes = SellerProfile::create(['user_id' => $shoesUser->id, 'store_name' => 'متجر الأحذية', 'status' => 'approved', 'commission_rate' => 10]);
        $this->customer = User::factory()->create(['role' => 'customer']);
    }

    /**
     * طلب بطرد لكل متجر: [متجر، حالة الطرد، سعر المنتج، طريقة التوصيل].
     *
     * @param  list<array{0: SellerProfile, 1: string, 2?: int, 3?: string}>  $parcels
     */
    private function order(array $parcels, array $attributes = []): Order
    {
        $total = array_sum(array_map(fn ($p) => ($p[2] ?? 10000) + 1000, $parcels));
        $order = Order::create($attributes + [
            'order_number' => 'TS-'.strtoupper(Str::random(6)), 'user_id' => $this->customer->id,
            'status' => 'pending', 'payment_status' => 'unpaid',
            'subtotal' => $total - 1000 * count($parcels), 'shipping_fee' => 1000 * count($parcels), 'discount_amount' => 0, 'total' => $total,
            'shipping_name' => 'سارة', 'shipping_phone' => '0933111222', 'shipping_address' => 'دمشق',
        ]);
        foreach ($parcels as $parcel) {
            [$vendor, $status] = $parcel;
            $price = $parcel[2] ?? 10000;
            $product = Product::create([
                'vendor_id' => $vendor->id, 'category_id' => Category::create(['name' => 'قسم', 'slug' => 'c-'.Str::random(5)])->id,
                'name' => 'منتج', 'slug' => 'p-'.Str::random(6), 'sku' => 'S-'.Str::random(8), 'price' => $price,
                'stock_quantity' => 8, 'status' => 'active', 'admin_approved_at' => now(),
            ]);
            OrderItem::create([
                'order_id' => $order->id, 'product_id' => $product->id, 'vendor_id' => $vendor->id,
                'product_name' => 'منتج '.$vendor->store_name, 'unit_price' => $price, 'quantity' => 1, 'subtotal' => $price,
            ]);
            Shipment::create([
                'order_id' => $order->id, 'seller_profile_id' => $vendor->id, 'status' => $status,
                'shipping_fee' => 1000, 'delivery_mode' => $parcel[3] ?? 'platform',
            ]);
        }
        Payment::create(['order_id' => $order->id, 'method' => 'cash_on_delivery', 'status' => 'pending', 'amount' => $total]);

        return $order;
    }

    private function parcelOf(Order $order, SellerProfile $vendor): Shipment
    {
        return $order->shipments()->where('seller_profile_id', $vendor->id)->firstOrFail();
    }

    public function test_the_seller_cannot_mark_a_courier_parcel_delivered(): void
    {
        $order = $this->order([[$this->roses, 'shipped']]);

        $this->actingAs($this->roseUser)->post(route('seller.orders.updateStatus', $order), ['status' => 'delivered'])
            ->assertSessionHas('error', SellerOrderService::PLATFORM_DELIVERS);
        $this->actingAs($this->roseUser, 'sanctum')->putJson("/api/v1/seller/orders/{$order->id}/status", ['status' => 'delivered'])
            ->assertStatus(422)->assertJsonPath('message', SellerOrderService::PLATFORM_DELIVERS);

        $this->assertSame('shipped', $this->parcelOf($order, $this->roses)->status);
        $this->assertSame('unpaid', $order->fresh()->payment_status, 'لم يُعلَّم الطلب مدفوعاً');
        $this->assertNull($this->roses->wallet()->first(), 'لم تدخل أرباح المحفظة');
        $this->actingAs($this->roseUser, 'sanctum')->getJson("/api/v1/seller/orders/{$order->id}")
            ->assertJsonPath('parcel.next_statuses', [])
            ->assertJsonPath('parcel.platform_delivers_note', SellerOrderService::PLATFORM_DELIVERS);
    }

    public function test_the_seller_still_marks_his_own_delivery_delivered(): void
    {
        $order = $this->order([[$this->roses, 'shipped', 10000, 'self']]);

        $code = app(DeliveryProof::class)->codeFor($this->parcelOf($order, $this->roses));
        $this->actingAs($this->roseUser)->post(route('seller.orders.updateStatus', $order), ['status' => 'delivered', 'delivery_code' => $code])
            ->assertSessionHas('success');

        $this->assertSame('delivered', $this->parcelOf($order, $this->roses)->status);
    }

    public function test_cancelling_a_parcel_needs_a_reason_that_reaches_the_customer(): void
    {
        $order = $this->order([[$this->roses, 'pending'], [$this->shoes, 'pending']]);

        $this->actingAs($this->roseUser)->post(route('seller.orders.updateStatus', $order), ['status' => 'cancelled'])
            ->assertSessionHas('error', SellerOrderService::REASON_REQUIRED);
        $this->actingAs($this->roseUser, 'sanctum')->putJson("/api/v1/seller/orders/{$order->id}/status", ['status' => 'cancelled', 'reason' => '  '])
            ->assertStatus(422);
        $this->assertSame('pending', $this->parcelOf($order, $this->roses)->status);

        $this->actingAs($this->roseUser, 'sanctum')->putJson("/api/v1/seller/orders/{$order->id}/status", ['status' => 'cancelled', 'reason' => 'نفدت الكمية'])
            ->assertOk();

        $this->assertSame('cancelled', $this->parcelOf($order, $this->roses)->status);
        $notice = AppNotification::where('user_id', $this->customer->id)->where('type', 'shipment_updated')->latest('id')->firstOrFail();
        $this->assertStringContainsString('نفدت الكمية', $notice->body);
    }

    public function test_the_list_shows_one_row_per_parcel_with_the_store_own_status(): void
    {
        // طلب من متجرين: الورد ألغى طرده، والأحذية ما زالت تجهّز
        $shared = $this->order([[$this->roses, 'cancelled'], [$this->shoes, 'processing']], ['status' => 'processing']);

        $this->actingAs($this->roseUser)->get(route('seller.orders.index'))
            ->assertOk()
            ->assertSee($shared->order_number)
            ->assertSee('ملغي')
            ->assertDontSee('منتج متجر الأحذية');

        $rows = $this->actingAs($this->roseUser, 'sanctum')->getJson('/api/v1/seller/orders')->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame('cancelled', $rows[0]['parcel_status']);
        $this->assertSame(110, $rows[0]['total'], 'قيمة طرد الورد وحده: منتجه وأجرة شحنه');
    }

    public function test_the_seller_searches_and_filters_his_parcels(): void
    {
        $fresh = $this->order([[$this->roses, 'pending']]);
        $late = $this->order([[$this->roses, 'processing']], ['shipping_name' => 'خالد']);
        Order::whereKey($late->id)->update(['created_at' => now()->subDays(5)]);
        $shipped = $this->order([[$this->roses, 'shipped']]);

        $numbers = fn (array $query) => collect($this->actingAs($this->roseUser, 'sanctum')
            ->getJson('/api/v1/seller/orders?'.http_build_query($query))->assertOk()->json('data'))->pluck('order_number')->all();

        $this->assertSame([$fresh->order_number], $numbers(['view' => 'new']));
        $this->assertSame([$late->order_number], $numbers(['view' => 'late']));
        $this->assertSame([$shipped->order_number], $numbers(['view' => 'shipped']));
        $this->assertSame([$late->order_number], $numbers(['q' => 'خالد']));
        $this->assertSame([$fresh->order_number], $numbers(['q' => $fresh->order_number]));

        $meta = $this->actingAs($this->roseUser, 'sanctum')->getJson('/api/v1/seller/orders')->json('meta');
        $this->assertSame(3, $meta['counts']['all']);
        $this->assertSame(1, $meta['counts']['late']);

        $this->actingAs($this->roseUser)->get(route('seller.orders.index', ['view' => 'late']))
            ->assertOk()->assertSee($late->order_number)->assertDontSee($fresh->order_number);
    }

    public function test_the_order_page_shows_only_the_store_parcel_amount(): void
    {
        $order = $this->order([[$this->roses, 'pending', 10000], [$this->shoes, 'pending', 77700]]);

        $this->actingAs($this->roseUser)->get(route('seller.orders.show', $order))
            ->assertOk()
            ->assertSee('قيمة طردك')
            ->assertSee('110 ل.س')
            ->assertDontSee(number_format($order->total / 100));

        $this->actingAs($this->roseUser, 'sanctum')->getJson("/api/v1/seller/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.total', 110)
            ->assertJsonPath('data.shipping_fee', 10)
            ->assertJsonPath('parcel.total', 110);
    }
}
