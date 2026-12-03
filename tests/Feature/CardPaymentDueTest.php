<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** طلب بطاقة لم يُدفع: يرى الزبون أنه بانتظار الدفع، ومتى يُلغى، وزر "أكمل الدفع". */
class CardPaymentDueTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = User::factory()->create(['role' => 'customer', 'status' => 'active', 'first_name' => 'Sam', 'last_name' => 'Lee']);
    }

    private function order(string $method, string $paymentStatus = 'pending'): Order
    {
        $order = Order::create([
            'order_number' => 'TS-'.Str::upper(Str::random(10)),
            'user_id' => $this->customer->id, 'status' => 'pending', 'payment_status' => $paymentStatus,
            'subtotal' => 10000, 'shipping_fee' => 0, 'discount_amount' => 0, 'total' => 10000,
            'shipping_name' => 'Sam Lee', 'shipping_phone' => '0999999999', 'shipping_address' => 'Damascus',
        ]);
        Payment::create(['order_id' => $order->id, 'method' => $method, 'status' => $paymentStatus, 'amount' => 10000]);

        return $order;
    }

    public function test_an_unpaid_card_order_asks_the_customer_to_complete_the_payment(): void
    {
        $order = $this->order('card');

        $this->actingAs($this->customer)
            ->get(route('customer.orders.show', $order))
            ->assertOk()
            ->assertSee('هذا الطلب بانتظار الدفع.')
            ->assertSee('ادفع خلال 30 دقيقة')
            ->assertSee(route('customer.checkout.pay', $order));

        $this->get(route('customer.orders.index'))->assertOk()->assertSee('بانتظار الدفع');

        $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/v1/orders/'.$order->id)
            ->assertOk()
            ->assertJsonPath('data.card_payment_deadline', $order->created_at->addMinutes(30)->toIso8601String());
    }

    public function test_after_the_deadline_the_customer_is_told_it_will_be_cancelled(): void
    {
        $order = $this->order('card');
        $this->travel(31)->minutes();

        $this->actingAs($this->customer)
            ->get(route('customer.orders.show', $order))
            ->assertOk()
            ->assertSee('انتهت مهلة دفع هذا الطلب')
            ->assertDontSee(route('customer.checkout.pay', $order));
    }

    public function test_paid_and_cash_on_delivery_orders_show_no_payment_box(): void
    {
        foreach ([$this->order('card', 'paid'), $this->order('cash_on_delivery')] as $order) {
            $this->actingAs($this->customer)
                ->get(route('customer.orders.show', $order))
                ->assertOk()
                ->assertDontSee('id="card-payment-due"', false);

            $this->actingAs($this->customer, 'sanctum')
                ->getJson('/api/v1/orders/'.$order->id)
                ->assertOk()
                ->assertJsonPath('data.card_payment_deadline', null);
        }

        $this->actingAs($this->customer)->get(route('customer.orders.index'))->assertOk()->assertDontSee('بانتظار الدفع');
    }
}
