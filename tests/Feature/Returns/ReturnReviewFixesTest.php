<?php

namespace Tests\Feature\Returns;

use App\Models\AppNotification;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\Shipment;
use App\Models\User;
use App\Returns\ReturnService;
use App\Shipping\ParcelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * مراجعة المرتجعات: كل متجر يُرجَع بعد وصول طرده هو، أجرة شحن طرده تُعاد بخطأ البائع،
 * والمدير يُبلَّغ ويُذكَّر بمرتجع استُلم ولم يُسترد ثمنه.
 */
class ReturnReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    private User $roseUser;

    private SellerProfile $roses;

    private SellerProfile $shoes;

    private User $admin;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->customer = User::factory()->create(['role' => 'customer']);
        $this->roseUser = User::factory()->create(['role' => 'seller']);
        $this->roses = SellerProfile::create(['user_id' => $this->roseUser->id, 'store_name' => 'متجر الورد', 'status' => 'approved', 'commission_rate' => 10]);
        $this->shoes = SellerProfile::create(['user_id' => User::factory()->create(['role' => 'seller'])->id, 'store_name' => 'متجر الأحذية', 'status' => 'approved', 'commission_rate' => 10]);

        // طلب من متجرين، لكل متجر طرد بأجرة 10 ل.س، والطردان في الطريق
        $this->order = Order::create([
            'order_number' => 'TS-'.strtoupper(Str::random(6)), 'user_id' => $this->customer->id,
            'status' => 'shipped', 'payment_status' => 'unpaid',
            'subtotal' => 20000, 'shipping_fee' => 2000, 'discount_amount' => 0, 'total' => 22000,
            'shipping_name' => 'سارة', 'shipping_phone' => '0999999999', 'shipping_address' => 'دمشق',
        ]);
        foreach ([$this->roses, $this->shoes] as $vendor) {
            $product = Product::create([
                'vendor_id' => $vendor->id, 'category_id' => Category::create(['name' => 'قسم', 'slug' => 'c-'.Str::random(5)])->id,
                'name' => 'منتج '.$vendor->store_name, 'slug' => 'p-'.Str::random(6), 'sku' => 'S-'.Str::random(8), 'price' => 10000,
                'stock_quantity' => 8, 'status' => 'active', 'admin_approved_at' => now(),
            ]);
            OrderItem::create(['order_id' => $this->order->id, 'product_id' => $product->id, 'vendor_id' => $vendor->id,
                'product_name' => $product->name, 'unit_price' => 10000, 'quantity' => 1, 'subtotal' => 10000]);
            Shipment::create(['order_id' => $this->order->id, 'seller_profile_id' => $vendor->id, 'status' => 'shipped',
                'shipping_fee' => 1000, 'shipping_cost' => 1000]);
        }
        Payment::create(['order_id' => $this->order->id, 'method' => 'cash_on_delivery', 'status' => 'pending', 'amount' => 22000]);

        // وصل طرد الورد وحده
        app(ParcelService::class)->change($this->parcel($this->roses), 'delivered');
    }

    private function parcel(SellerProfile $vendor): Shipment
    {
        return $this->order->shipments()->where('seller_profile_id', $vendor->id)->firstOrFail();
    }

    private function roseLine(): OrderItem
    {
        return $this->order->items()->where('vendor_id', $this->roses->id)->firstOrFail();
    }

    public function test_a_delivered_parcel_is_returned_without_waiting_for_the_other_store(): void
    {
        $this->assertSame('shipped', $this->order->fresh()->status, 'طرد الأحذية ما زال في الطريق');
        $returns = app(ReturnService::class);

        $this->assertSame(1, $returns->returnableQuantity($this->roseLine()->fresh()));
        $this->assertSame(0, $returns->returnableQuantity($this->order->items()->where('vendor_id', $this->shoes->id)->first()));

        $request = $returns->create($this->customer, $this->order->fresh(), [$this->roseLine()->id => 1], 'damaged', 'مكسور');
        $this->assertSame('requested', $request->status);

        // مرتجع الورد المفتوح لا يمنع إلغاء طرد الأحذية
        app(ParcelService::class)->change($this->parcel($this->shoes), 'cancelled');
        $this->assertSame('cancelled', $this->parcel($this->shoes)->status);
    }

    public function test_a_seller_fault_return_refunds_that_store_parcel_shipping(): void
    {
        $returns = app(ReturnService::class);
        $request = $returns->create($this->customer, $this->order->fresh(), [$this->roseLine()->id => 1], 'damaged', 'مكسور');
        $returns->sellerApprove($this->roses, $request);
        $returns->confirmReceived($this->roseUser, $request->fresh());

        $request->refresh();
        $this->assertSame(1000, (int) $request->shipping_refund, 'أجرة شحن طرد الورد وحده');
        $this->assertSame(10000 + 1000, (int) $request->refund_amount);
    }

    public function test_the_admin_is_told_and_reminded_about_a_received_return_waiting_for_its_refund(): void
    {
        $returns = app(ReturnService::class);
        $request = $returns->create($this->customer, $this->order->fresh(), [$this->roseLine()->id => 1], 'changed_mind', null);
        $returns->sellerApprove($this->roses, $request);
        $returns->confirmReceived($this->roseUser, $request->fresh());

        $notices = fn () => AppNotification::where('user_id', $this->admin->id)->where('type', 'return_awaiting_refund');
        $this->assertSame(1, $notices()->count());

        $this->artisan('returns:daily')->assertSuccessful();
        $this->assertSame(1, $notices()->count(), 'لا تذكير قبل يومين');

        $request->update(['received_at' => now()->subDays(3)]);
        $this->artisan('returns:daily')->assertSuccessful();
        $this->assertSame(2, $notices()->count());
        $this->assertStringContainsString('تذكير', $notices()->latest('id')->first()->title);
    }
}
