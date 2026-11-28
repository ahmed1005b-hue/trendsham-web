<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ShipmentController;
use App\Models\AppNotification;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\Shipment;
use App\Models\StaffActivity;
use App\Models\User;
use App\Services\OrderArchiver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * المرحلة الثانية لطلبات فريق المنصة: البحث والتصفية، السجل الزمني، أدوات الطرود للموظف،
 * رفض الاستلام من التطبيق، وقواعد الأرشفة.
 */
class StaffOrderToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $employee;

    private User $sellerUser;

    private SellerProfile $vendor;

    private Product $product;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->employee = User::factory()->create([
            'role' => 'employee', 'employee_status' => 'approved', 'status' => 'active', 'employee_permissions' => ['orders'],
        ]);
        $this->sellerUser = User::factory()->create(['role' => 'seller']);
        $this->vendor = SellerProfile::create(['user_id' => $this->sellerUser->id, 'store_name' => 'متجر الورد', 'status' => 'approved', 'commission_rate' => 10]);
        $this->product = $this->productOf($this->vendor);
        $this->customer = User::factory()->create(['role' => 'customer', 'first_name' => 'سارة', 'phone' => '0933111222']);
    }

    private function productOf(SellerProfile $vendor): Product
    {
        return Product::create([
            'vendor_id' => $vendor->id, 'category_id' => Category::create(['name' => 'قسم', 'slug' => 'c-'.Str::random(5)])->id,
            'name' => 'منتج', 'slug' => 'p-'.Str::random(6), 'sku' => 'S-'.Str::random(8), 'price' => 10000,
            'stock_quantity' => 8, 'status' => 'active', 'admin_approved_at' => now(),
        ]);
    }

    private function order(array $attributes = [], ?Product $product = null, ?User $customer = null): Order
    {
        $product ??= $this->product;
        $order = Order::create($attributes + [
            'order_number' => 'TS-'.strtoupper(Str::random(6)), 'user_id' => ($customer ?? $this->customer)->id,
            'status' => 'pending', 'payment_status' => 'unpaid',
            'subtotal' => 10000, 'shipping_fee' => 0, 'discount_amount' => 0, 'total' => 10000,
            'shipping_name' => 'a', 'shipping_phone' => '0999999999', 'shipping_address' => 'b',
        ]);
        OrderItem::create([
            'order_id' => $order->id, 'product_id' => $product->id, 'vendor_id' => $product->vendor_id,
            'product_name' => 'منتج', 'unit_price' => 10000, 'quantity' => 1, 'subtotal' => 10000,
        ]);
        Payment::create(['order_id' => $order->id, 'method' => 'cash_on_delivery', 'status' => 'pending', 'amount' => 10000]);
        Shipment::create(['order_id' => $order->id, 'seller_profile_id' => $product->vendor_id, 'status' => $attributes['status'] ?? 'pending', 'shipping_fee' => 0]);

        return $order;
    }

    public function test_staff_search_and_filter_orders_on_the_web_and_in_the_app(): void
    {
        $sara = $this->order(['order_number' => 'TS-SARA01']);
        $otherStore = SellerProfile::create(['user_id' => User::factory()->create(['role' => 'seller'])->id, 'store_name' => 'متجر الأحذية', 'status' => 'approved', 'commission_rate' => 10]);
        $other = $this->order(['order_number' => 'TS-OTHER1', 'payment_status' => 'paid'], $this->productOf($otherStore),
            User::factory()->create(['role' => 'customer', 'first_name' => 'خالد', 'phone' => '0944000000']));

        $this->actingAs($this->admin)->get(route('admin.orders.index', ['q' => '0933111']))
            ->assertOk()->assertSee('TS-SARA01')->assertDontSee('TS-OTHER1');
        $this->actingAs($this->employee)->get(route('employee.orders.index', ['store' => $otherStore->id]))
            ->assertOk()->assertSee('TS-OTHER1')->assertDontSee('TS-SARA01');
        $this->actingAs($this->admin)->get(route('admin.orders.index', ['payment' => 'unpaid']))
            ->assertSee('TS-SARA01')->assertDontSee('TS-OTHER1');

        $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/admin/orders?q=SARA')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $sara->id);
        $this->actingAs($this->employee, 'sanctum')->getJson('/api/v1/employee/orders?payment=paid')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $other->id);
    }

    public function test_the_late_view_matches_the_dashboard_and_only_the_admin_sees_the_archive(): void
    {
        $late = $this->order(['order_number' => 'TS-LATE01']);
        $late->forceFill(['created_at' => now()->subDays(5)])->save();
        $this->order(['order_number' => 'TS-FRESH1']);
        $archived = $this->order(['order_number' => 'TS-ARCH01', 'status' => 'cancelled', 'archived_at' => now()]);

        $this->actingAs($this->employee)->get(route('employee.orders.index', ['view' => 'late']))
            ->assertOk()->assertSee('TS-LATE01')->assertDontSee('TS-FRESH1');
        $this->actingAs($this->employee, 'sanctum')->getJson('/api/v1/employee/dashboard')->assertJsonPath('data.late_orders', 1);

        // الموظف لا يرى الأرشيف ولو طلبه
        $this->actingAs($this->employee)->get(route('employee.orders.index', ['view' => 'archived']))
            ->assertOk()->assertDontSee('TS-ARCH01')->assertSee('TS-FRESH1');
        $this->actingAs($this->employee, 'sanctum')->getJson('/api/v1/employee/orders?view=archived')
            ->assertJsonMissing(['id' => $archived->id]);

        $this->actingAs($this->admin)->get(route('admin.orders.index'))->assertDontSee('TS-ARCH01');
        $this->actingAs($this->admin)->get(route('admin.orders.index', ['view' => 'archived']))
            ->assertSee('TS-ARCH01')->assertDontSee('TS-FRESH1');
    }

    public function test_the_order_page_shows_a_timeline_of_what_happened(): void
    {
        $order = $this->order();
        $this->actingAs($this->employee)->put(route('employee.orders.updateStatus', $order), ['status' => 'processing']);
        $this->actingAs($this->employee)->put(route('employee.orders.updateStatus', $order), ['status' => 'shipped']);

        $this->actingAs($this->admin)->get(route('admin.orders.show', $order))
            ->assertOk()
            ->assertSeeInOrder(['السجل الزمني للطلب', 'أنشأ الزبون الطلب', 'الدفع عند الاستلام', 'قيد التجهيز', 'شُحن الطرد'])
            ->assertSee($this->employee->name.' (موظف)');

        $timeline = $this->actingAs($this->admin, 'sanctum')->getJson("/api/v1/admin/orders/{$order->id}")
            ->assertOk()->json('data.timeline');
        $this->assertSame(['created', 'staff', 'staff', 'shipped'], array_column($timeline, 'kind'));
        $this->actingAs($this->employee, 'sanctum')->getJson("/api/v1/employee/orders/{$order->id}")
            ->assertOk()->assertJsonPath('data.timeline.0.kind', 'created');
    }

    public function test_the_employee_uses_the_parcel_tools_with_the_same_rules(): void
    {
        $order = $this->order();
        $parcel = $order->shipments()->sole();

        $this->actingAs($this->employee)->get(route('employee.orders.show', $order))
            ->assertOk()->assertSee(route('employee.shipments.update', [$order, $parcel]));

        $this->actingAs($this->employee)->put(route('employee.shipments.update', [$order, $parcel]), ['status' => 'shipped', 'tracking_number' => 'KR-1'])
            ->assertSessionHas('success');
        $this->assertSame('shipped', $parcel->fresh()->status);
        $this->assertSame('KR-1', $parcel->fresh()->tracking_number);
        $this->assertSame('غيّر حالة طرد «متجر الورد» في الطلب '.$order->order_number.' إلى «تم الشحن»',
            StaffActivity::where('action', 'order.parcel_status')->sole()->description());

        // المشحون لا يُلغى (بل رفض الاستلام)
        $this->actingAs($this->employee, 'sanctum')
            ->putJson("/api/v1/employee/orders/{$order->id}/shipments/{$parcel->id}", ['status' => 'cancelled', 'reason' => 'x'])
            ->assertUnprocessable()->assertJsonPath('message', ShipmentController::SHIPPED_CANCEL_MESSAGE);

        $this->actingAs($this->employee, 'sanctum')
            ->putJson("/api/v1/employee/orders/{$order->id}/shipments/{$parcel->id}", ['status' => 'delivered'])
            ->assertOk()->assertJsonPath('data.status', 'delivered');
        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/v1/admin/orders/{$order->id}/shipments/{$parcel->id}", ['status' => 'processing'])
            ->assertUnprocessable()->assertJsonPath('message', ShipmentController::DELIVERED_MESSAGE);
        $this->assertSame('delivered', $parcel->fresh()->status);
    }

    public function test_cancelling_a_parcel_needs_a_reason_that_reaches_the_customer_and_seller(): void
    {
        $otherStore = SellerProfile::create(['user_id' => User::factory()->create(['role' => 'seller'])->id, 'store_name' => 'متجر الأحذية', 'status' => 'approved', 'commission_rate' => 10]);
        $order = $this->order();
        $otherProduct = $this->productOf($otherStore);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $otherProduct->id, 'vendor_id' => $otherStore->id, 'product_name' => 'حذاء', 'unit_price' => 10000, 'quantity' => 1, 'subtotal' => 10000]);
        Shipment::create(['order_id' => $order->id, 'seller_profile_id' => $otherStore->id, 'status' => 'pending', 'shipping_fee' => 0]);
        $parcel = $order->shipments()->where('seller_profile_id', $this->vendor->id)->sole();

        $this->actingAs($this->employee)->put(route('employee.shipments.update', [$order, $parcel]), ['status' => 'cancelled'])
            ->assertSessionHas('error', 'اكتب سبب الإلغاء.');
        $this->assertSame('pending', $parcel->fresh()->status);

        $this->actingAs($this->employee)->put(route('employee.shipments.update', [$order, $parcel]), ['status' => 'cancelled', 'reason' => 'نفدت الكمية'])
            ->assertSessionHas('success');
        $this->assertSame('cancelled', $parcel->fresh()->status);
        $this->assertNotSame('cancelled', $order->fresh()->status, 'طرد المتجر الآخر ماضٍ');
        $this->assertTrue(AppNotification::where('user_id', $this->customer->id)->where('body', 'like', '%نفدت الكمية%')->exists());
        $this->assertTrue(AppNotification::where('user_id', $this->sellerUser->id)->where('body', 'like', '%نفدت الكمية%')->exists());
        $this->assertSame('order.parcel_cancel', StaffActivity::latest('id')->value('action'));
    }

    public function test_refused_delivery_is_recorded_from_the_app(): void
    {
        $order = $this->order(['status' => 'shipped']);
        $parcel = $order->shipments()->sole();

        $this->actingAs($this->employee, 'sanctum')->postJson("/api/v1/employee/orders/{$order->id}/parcels/{$parcel->id}/refused")
            ->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.refused', true);
        $this->assertNotNull($parcel->fresh()->refused_at);
        $this->assertSame('order.refused', StaffActivity::latest('id')->value('action'));
        $this->assertTrue(AppNotification::where('user_id', $this->sellerUser->id)->where('type', 'seller_order_updated')->exists());

        $this->actingAs($this->admin, 'sanctum')->postJson("/api/v1/admin/orders/{$order->id}/parcels/{$parcel->id}/refused")
            ->assertUnprocessable();
    }

    public function test_only_finished_orders_are_archived(): void
    {
        $open = $this->order();
        $this->actingAs($this->employee)->post(route('employee.orders.archive', $open))
            ->assertSessionHas('error', OrderArchiver::NOT_FINISHED);
        $this->actingAs($this->employee, 'sanctum')->postJson("/api/v1/employee/orders/{$open->id}/archive")
            ->assertUnprocessable();
        $this->assertNull($open->fresh()->archived_at);

        $delivered = $this->order(['status' => 'delivered']);
        $delivered->shipments()->update(['delivered_at' => now()->subDays(2)]);
        $this->actingAs($this->employee)->get(route('employee.orders.show', $delivered))
            ->assertOk()->assertSee('مدة الإرجاع لم تنتهِ بعد')->assertDontSee(route('employee.orders.archive', $delivered));
        $this->actingAs($this->employee, 'sanctum')->getJson("/api/v1/employee/orders/{$delivered->id}")
            ->assertJsonPath('data.archive_blocker', fn ($text) => str_contains((string) $text, 'مدة الإرجاع'));

        $delivered->shipments()->update(['delivered_at' => now()->subDays(30)]);
        $this->actingAs($this->employee)->post(route('employee.orders.archive', $delivered))
            ->assertRedirect(route('employee.orders.index'));
        $this->assertNotNull($delivered->fresh()->archived_at);

        $cancelled = $this->order(['status' => 'cancelled']);
        $this->actingAs($this->employee, 'sanctum')->postJson("/api/v1/employee/orders/{$cancelled->id}/archive")->assertOk();
        $this->assertNotNull($cancelled->fresh()->archived_at);
        $this->actingAs($this->employee)->get(route('employee.orders.show', $cancelled))->assertNotFound();
    }
}
