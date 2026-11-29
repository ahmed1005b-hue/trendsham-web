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
use App\Models\StaffActivity;
use App\Models\User;
use App\Payments\Contracts\WebhookEvent;
use App\Services\PaymentService;
use App\Services\SellerOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * مراجعة قسم الدفع: دفعات تحتاج استرجاعاً تُتابَع حتى تُرد، الطلب الملغى لا تبقى دفعته «منتظرة»،
 * والزبون يعرف أن ثمن طرد أُلغي من طلبه المدفوع عاد لرصيده.
 */
class PaymentReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->customer = User::factory()->create(['role' => 'customer', 'first_name' => 'سارة']);
    }

    private function order(array $attributes = []): Order
    {
        return Order::create($attributes + [
            'order_number' => 'TS-'.strtoupper(Str::random(6)), 'user_id' => $this->customer->id,
            'status' => 'pending', 'payment_status' => 'unpaid',
            'subtotal' => 10000, 'shipping_fee' => 1500, 'discount_amount' => 0, 'total' => 11500,
            'shipping_name' => 'سارة', 'shipping_phone' => '0999999999', 'shipping_address' => 'دمشق',
        ]);
    }

    private function cardPayment(Order $order, string $status = 'pending'): Payment
    {
        return Payment::create([
            'order_id' => $order->id, 'method' => 'card', 'gateway' => 'sandbox', 'status' => $status,
            'amount' => $order->total, 'reference' => (string) Str::uuid(), 'currency' => 'SYP',
        ]);
    }

    public function test_money_taken_for_a_cancelled_order_is_listed_until_the_admin_records_the_refund(): void
    {
        $order = $this->order(['status' => 'cancelled']);
        $payment = $this->cardPayment($order);

        app(PaymentService::class)->apply($payment->reference, new WebhookEvent($payment->reference, 'paid', 'TX-9', 11500.0));

        $this->assertSame('duplicate', $payment->fresh()->status);
        $this->actingAs($this->admin)->get(route('admin.payments.refunds'))
            ->assertOk()->assertSee($order->order_number)->assertSee('TX-9')->assertSee('أكّد البنك الدفع بعد إلغاء الطلب');
        $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/admin/payments/refunds')
            ->assertOk()->assertJsonPath('data.0.id', $payment->id)->assertJsonPath('data.0.amount', 115);

        $this->actingAs($this->admin, 'sanctum')->postJson("/api/v1/admin/payments/{$payment->id}/refunded", ['method' => 'card', 'note' => 'رُدّت للبطاقة'])
            ->assertOk();

        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertSame('card', $payment->fresh()->payload['refund']['method']);
        $this->assertTrue(StaffActivity::where('action', 'payment.refunded')->exists());
        $notice = AppNotification::where('user_id', $this->customer->id)->where('type', 'payment_refunded')->sole();
        $this->assertStringContainsString('115', $notice->body);
        $this->actingAs($this->admin)->get(route('admin.payments.refunds'))->assertDontSee('TX-9');

        $this->actingAs($this->admin, 'sanctum')->postJson("/api/v1/admin/payments/{$payment->id}/refunded", ['method' => 'card'])
            ->assertStatus(422);
    }

    public function test_a_wrong_amount_from_the_bank_waits_for_a_refund_and_alerts_the_admin(): void
    {
        $order = $this->order(['status' => 'pending']);
        $payment = $this->cardPayment($order);

        app(PaymentService::class)->apply($payment->reference, new WebhookEvent($payment->reference, 'paid', 'TX-5', 5000.0));

        $this->assertSame('duplicate', $payment->fresh()->status);
        $this->assertSame(5000, (int) $payment->fresh()->amount, 'المبلغ المقبوض فعلاً');
        $this->assertNotSame('paid', $order->fresh()->payment_status);
        $this->assertTrue(AppNotification::where('user_id', $this->admin->id)->where('type', 'payment_duplicate')->exists());
        $this->actingAs($this->admin)->get(route('admin.payments.refunds'))->assertSee('قبض البنك مبلغاً غير ثمن الطلب');
    }

    public function test_only_the_admin_records_refunds(): void
    {
        $employee = User::factory()->create(['role' => 'employee', 'employee_status' => 'approved', 'status' => 'active', 'employee_permissions' => ['orders']]);
        $payment = $this->cardPayment($this->order(['status' => 'cancelled']), 'duplicate');

        $this->actingAs($this->customer, 'sanctum')->postJson("/api/v1/admin/payments/{$payment->id}/refunded", ['method' => 'cash'])->assertForbidden();
        $this->actingAs($employee, 'sanctum')->postJson("/api/v1/admin/payments/{$payment->id}/refunded", ['method' => 'cash'])->assertForbidden();
        $this->assertSame('duplicate', $payment->fresh()->status);
    }

    public function test_a_cancelled_order_closes_its_pending_payment_and_cannot_be_marked_paid(): void
    {
        $order = $this->order();
        $payment = Payment::create(['order_id' => $order->id, 'method' => 'cash_on_delivery', 'status' => 'pending', 'amount' => 11500, 'reference' => (string) Str::uuid()]);

        $order->changeStatus('cancelled');

        $this->assertSame('cancelled', $payment->fresh()->status);
        $payment->update(['status' => 'pending']); // دفعة قديمة بقيت منتظرة قبل الإصلاح
        $this->actingAs($this->admin)->post(route('admin.payments.markPaid', $order))->assertStatus(409);
        $this->assertNotSame('paid', $order->fresh()->payment_status);
    }

    public function test_the_customer_is_told_a_cancelled_parcel_of_a_paid_order_went_back_to_his_balance(): void
    {
        $sellerUser = User::factory()->create(['role' => 'seller']);
        $roses = SellerProfile::create(['user_id' => $sellerUser->id, 'store_name' => 'متجر الورد', 'status' => 'approved', 'commission_rate' => 10]);
        $shoes = SellerProfile::create(['user_id' => User::factory()->create(['role' => 'seller'])->id, 'store_name' => 'متجر الأحذية', 'status' => 'approved', 'commission_rate' => 10]);
        $order = $this->order(['status' => 'paid', 'payment_status' => 'paid', 'subtotal' => 20000, 'shipping_fee' => 2000, 'total' => 22000]);
        foreach ([$roses, $shoes] as $vendor) {
            $product = Product::create([
                'vendor_id' => $vendor->id, 'category_id' => Category::create(['name' => 'قسم', 'slug' => 'c-'.Str::random(5)])->id,
                'name' => 'منتج', 'slug' => 'p-'.Str::random(6), 'sku' => 'S-'.Str::random(8), 'price' => 10000,
                'stock_quantity' => 8, 'status' => 'active', 'admin_approved_at' => now(),
            ]);
            OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'vendor_id' => $vendor->id,
                'product_name' => 'منتج', 'unit_price' => 10000, 'quantity' => 1, 'subtotal' => 10000]);
            Shipment::create(['order_id' => $order->id, 'seller_profile_id' => $vendor->id, 'status' => 'pending', 'shipping_fee' => 1000]);
        }
        $this->cardPayment($order, 'paid');

        app(SellerOrderService::class)->updateStatus($roses, $order, 'cancelled', null, 'نفدت الكمية');

        $notice = AppNotification::where('user_id', $this->customer->id)->where('type', 'shipment_updated')->latest('id')->firstOrFail();
        $this->assertStringContainsString('110 ل.س إلى رصيد الهدايا', $notice->body);
    }
}
