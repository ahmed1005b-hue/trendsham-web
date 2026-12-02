<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/**
 * الدفع بتحويل شام كاش: الزبون يحوّل لمحفظة المنصة ويكتب رقم العملية، والمدير يؤكد الدفع.
 * الطلب ينتظر الدفع مثل البطاقة: لا يصل البائع قبل التأكيد، ويُلغى إن لم يُكتب رقم العملية خلال ساعتين.
 */
class ShamCashPaymentTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    private function enable(): void
    {
        PlatformSetting::current()->update(['sham_cash_wallet' => 'SC-123456', 'sham_cash_holder' => 'تريندشام']);
    }

    private function payload(): array
    {
        return ['shipping_name' => 'a', 'shipping_phone' => '0999999999', 'shipping_address' => 'b', 'payment_method' => 'sham_cash'];
    }

    /** @return array{0: User, 1: Order} */
    private function placeOrder(): array
    {
        $this->enable();
        $a = $this->tenant('a');
        $this->actingAs($a['customer'], 'sanctum')->postJson('/api/v1/checkout', $this->payload())->assertCreated();

        return [$a['customer'], Order::where('user_id', $a['customer']->id)->latest('id')->firstOrFail()];
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'status' => 'active']);
    }

    public function test_sham_cash_is_offered_only_once_the_admin_sets_the_wallet(): void
    {
        $a = $this->tenant('a');

        $this->actingAs($a['customer'], 'sanctum')->getJson('/api/v1/payments/config')->assertJsonPath('sham_cash_enabled', false);
        $this->actingAs($a['customer'], 'sanctum')->postJson('/api/v1/checkout', $this->payload())
            ->assertStatus(422)->assertJsonValidationErrors('payment_method');

        $this->actingAs($this->admin(), 'sanctum')->putJson('/api/v1/admin/settings', [
            'commission_rate' => 10, 'story_fee' => 0, 'sham_cash_wallet' => 'SC-123456', 'sham_cash_holder' => 'تريندشام',
        ])->assertOk();
        $this->actingAs($a['customer'], 'sanctum')->getJson('/api/v1/payments/config')->assertJsonPath('sham_cash_enabled', true);
        $this->actingAs($a['customer'])->get(route('customer.checkout.show'))->assertSee('value="sham_cash"', false);
    }

    public function test_the_order_waits_for_payment_and_shows_where_to_transfer(): void
    {
        [$customer, $order] = $this->placeOrder();

        $this->assertSame('sham_cash', $order->payment->method);
        $this->assertTrue($order->isAwaitingOnlinePayment());
        $this->assertFalse(Order::releasedToSellers()->whereKey($order->id)->exists());

        $this->actingAs($customer, 'sanctum')->getJson("/api/v1/orders/{$order->id}")
            ->assertJsonPath('data.payment_method', 'sham_cash')
            ->assertJsonPath('data.payment_method_label', 'شام كاش')
            ->assertJsonPath('data.sham_cash.wallet', 'SC-123456')
            ->assertJsonPath('data.sham_cash.amount', $order->total / 100)
            ->assertJsonPath('data.sham_cash.can_submit', true);
        $this->actingAs($customer)->get(route('customer.orders.show', $order))->assertOk()
            ->assertSee('SC-123456')->assertSee('ادفع بشام كاش');
    }

    public function test_the_customer_sends_the_transfer_number_and_the_admin_is_told(): void
    {
        [$customer, $order] = $this->placeOrder();
        $admin = $this->admin();

        $this->actingAs($customer, 'sanctum')->postJson("/api/v1/orders/{$order->id}/sham-cash", ['reference' => 'نص'])
            ->assertStatus(422)->assertJsonValidationErrors('reference');
        $this->actingAs($this->tenant('b')['customer'], 'sanctum')->postJson("/api/v1/orders/{$order->id}/sham-cash", ['reference' => 'TX-998877'])
            ->assertNotFound();

        $this->actingAs($customer, 'sanctum')->postJson("/api/v1/orders/{$order->id}/sham-cash", ['reference' => 'TX-998877'])
            ->assertOk()->assertJsonPath('data.sham_cash.reference', 'TX-998877');
        $this->assertSame('TX-998877', $order->payment->fresh()->payer_reference);
        $this->assertTrue(AppNotification::where('user_id', $admin->id)->where('type', 'payment_reference')->exists());

        // الموقع: يصحح الرقم من صفحة الطلب، والمدير يراه معبّأً في خانة التأكيد
        $this->actingAs($customer)->from(route('customer.orders.show', $order))
            ->post(route('customer.orders.sham-cash', $order), ['reference' => 'TX-111222'])->assertSessionHas('success');
        $this->actingAs($admin)->get(route('admin.orders.show', $order))->assertOk()->assertSee('TX-111222');
    }

    public function test_confirming_the_payment_releases_the_order_to_the_seller(): void
    {
        [$customer, $order] = $this->placeOrder();

        $this->actingAs($this->admin())->post(route('admin.payments.markPaid', $order), ['transaction_ref' => 'TX-998877'])
            ->assertSessionHas('success');

        $order->refresh();
        $this->assertSame('paid', $order->payment_status);
        $this->assertTrue(Order::releasedToSellers()->whereKey($order->id)->exists());
        $this->actingAs($customer, 'sanctum')->getJson("/api/v1/orders/{$order->id}")->assertJsonPath('data.sham_cash', null);
        // لا دفع بالبطاقة فوق تحويل شام كاش
        $this->assertSame(1, Payment::where('order_id', $order->id)->count());
    }

    public function test_card_payment_cannot_be_started_on_a_sham_cash_order(): void
    {
        config(['payment.driver' => 'sandbox', 'payment.sandbox' => true]);
        [$customer, $order] = $this->placeOrder();

        $this->actingAs($customer, 'sanctum')->postJson('/api/v1/payments/start', ['order_id' => $order->id])
            ->assertStatus(422)->assertJsonPath('message', 'هذا الطلب بتحويل شام كاش. اكتب رقم عملية التحويل في صفحة الطلب.');
    }

    public function test_unpaid_orders_are_cancelled_after_two_hours_without_a_transfer_number(): void
    {
        [, $waiting] = $this->placeOrder();
        $sent = $waiting->replicate(['order_number']);

        // 40 دقيقة: مهلة البطاقة انتهت لكن مهلة شام كاش لا
        $waiting->forceFill(['created_at' => now()->subMinutes(40)])->save();
        $this->artisan('orders:cancel-unpaid')->assertSuccessful();
        $this->assertSame('pending', $waiting->fresh()->status);

        $waiting->forceFill(['created_at' => now()->subMinutes(121)])->save();
        $this->artisan('orders:cancel-unpaid')->assertSuccessful();
        $this->assertSame('cancelled', $waiting->fresh()->status);
        $this->assertSame(10, $waiting->items->first()->product->fresh()->stock_quantity);

        // كتب الزبون رقم العملية: ينتظر قرار المدير مهما طال
        $sent->order_number = 'TS-SENT-1';
        $sent->created_at = now()->subHours(5);
        $sent->save();
        Payment::create(['order_id' => $sent->id, 'method' => 'sham_cash', 'status' => 'pending', 'amount' => $sent->total,
            'payer_reference' => 'TX-1', 'payer_reference_at' => now()]);
        $this->artisan('orders:cancel-unpaid')->assertSuccessful();
        $this->assertSame('pending', $sent->fresh()->status);
    }
}
