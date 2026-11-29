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
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** تنبيه البائع اليومي بطروده التي لم يشحنها بعد مضي ثلاثة أيام. */
class LateParcelReminderTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = User::factory()->create(['role' => 'customer']);
    }

    private function store(string $name, string $status = 'approved'): SellerProfile
    {
        $user = User::factory()->create(['role' => 'seller']);

        return SellerProfile::create(['user_id' => $user->id, 'store_name' => $name, 'status' => $status, 'commission_rate' => 10]);
    }

    /** طلب بطرد لكل متجر، أُنشئ قبل $daysAgo أيام. */
    private function order(int $daysAgo, array $parcels, string $paymentMethod = 'cash_on_delivery', string $paymentStatus = 'unpaid'): Order
    {
        $order = Order::create([
            'order_number' => 'TS-'.strtoupper(Str::random(6)), 'user_id' => $this->customer->id,
            'status' => 'pending', 'payment_status' => $paymentStatus,
            'subtotal' => 10000, 'shipping_fee' => 0, 'discount_amount' => 0, 'total' => 10000,
            'shipping_name' => 'a', 'shipping_phone' => '0999999999', 'shipping_address' => 'b',
        ]);
        foreach ($parcels as [$vendor, $status]) {
            $product = Product::create([
                'vendor_id' => $vendor->id, 'category_id' => Category::create(['name' => 'قسم', 'slug' => 'c-'.Str::random(5)])->id,
                'name' => 'منتج', 'slug' => 'p-'.Str::random(6), 'sku' => 'S-'.Str::random(8), 'price' => 10000,
                'stock_quantity' => 8, 'status' => 'active', 'admin_approved_at' => now(),
            ]);
            OrderItem::create([
                'order_id' => $order->id, 'product_id' => $product->id, 'vendor_id' => $vendor->id,
                'product_name' => 'منتج', 'unit_price' => 10000, 'quantity' => 1, 'subtotal' => 10000,
            ]);
            Shipment::create(['order_id' => $order->id, 'seller_profile_id' => $vendor->id, 'status' => $status, 'shipping_fee' => 0]);
        }
        Payment::create(['order_id' => $order->id, 'method' => $paymentMethod, 'status' => $paymentStatus === 'paid' ? 'paid' : 'pending', 'amount' => 10000]);
        Order::whereKey($order->id)->update(['created_at' => now()->subDays($daysAgo)]);

        return $order;
    }

    private function reminders(SellerProfile $vendor)
    {
        return AppNotification::where('user_id', $vendor->user_id)->where('type', RemindLateParcels::TYPE);
    }

    public function test_each_store_is_told_only_about_its_own_late_parcels(): void
    {
        $roses = $this->store('متجر الورد');
        $shoes = $this->store('متجر الأحذية');

        // طلب من متجرين: الورد لم يشحن، الأحذية شحنت
        $shared = $this->order(4, [[$roses, 'pending'], [$shoes, 'shipped']]);
        $preparing = $this->order(5, [[$roses, 'processing']]);
        $this->order(1, [[$roses, 'pending']]);             // ما زال في المهلة
        $this->order(6, [[$roses, 'delivered']]);           // انتهى

        $this->artisan('sellers:remind-late-parcels')->assertSuccessful();

        $this->assertSame(0, $this->reminders($shoes)->count());
        $reminder = $this->reminders($roses)->sole();
        $this->assertStringContainsString('2', $reminder->title);
        $this->assertStringContainsString($shared->order_number, $reminder->body);
        $this->assertStringContainsString($preparing->order_number, $reminder->body);
        $this->assertSame('seller_orders', $reminder->group);
        $this->assertSame(['screen' => 'seller_order', 'id' => null], $reminder->target);
    }

    public function test_a_single_late_parcel_opens_its_order(): void
    {
        $roses = $this->store('متجر الورد');
        $order = $this->order(4, [[$roses, 'pending']]);

        $this->artisan('sellers:remind-late-parcels')->assertSuccessful();

        $this->assertSame(['screen' => 'seller_order', 'id' => $order->id], $this->reminders($roses)->sole()->target);
    }

    public function test_unpaid_card_archived_and_suspended_store_orders_are_skipped(): void
    {
        $roses = $this->store('متجر الورد');
        $this->order(4, [[$roses, 'pending']], 'card', 'unpaid');   // لم تصل للبائع بعد
        $archived = $this->order(4, [[$roses, 'pending']]);
        Order::whereKey($archived->id)->update(['archived_at' => now()]);
        $suspended = $this->store('متجر موقوف', 'suspended');
        $this->order(4, [[$suspended, 'pending']]);

        $this->artisan('sellers:remind-late-parcels')->assertSuccessful();

        $this->assertSame(0, $this->reminders($roses)->count());
        $this->assertSame(0, $this->reminders($suspended)->count());
    }

    public function test_the_reminder_runs_every_day(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('sellers:remind-late-parcels')->assertSuccessful();
    }
}
