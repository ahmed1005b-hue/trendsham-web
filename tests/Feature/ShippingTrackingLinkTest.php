<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\SellerProfile;
use App\Models\Shipment;
use App\Models\ShippingCompany;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * رابط التتبع لكل شركة شحن: المدير يضع رابطاً فيه {number}، فيرى الزبون زر «تتبّع الشحنة» على طرده.
 */
class ShippingTrackingLinkTest extends TestCase
{
    use RefreshDatabase;

    private function shipment(ShippingCompany $company, string $mode = 'platform'): Shipment
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $seller = User::factory()->create(['role' => 'seller']);
        $vendor = SellerProfile::create(['user_id' => $seller->id, 'store_name' => 'متجر', 'status' => 'approved', 'commission_rate' => 10]);
        $order = Order::create([
            'order_number' => 'TS-'.strtoupper(Str::random(6)), 'user_id' => $customer->id, 'status' => 'shipped', 'payment_status' => 'paid',
            'subtotal' => 10000, 'shipping_fee' => 0, 'discount_amount' => 0, 'total' => 10000,
            'shipping_name' => 'x', 'shipping_phone' => '0999', 'shipping_address' => 'x',
        ]);

        return Shipment::create([
            'order_id' => $order->id, 'seller_profile_id' => $vendor->id, 'shipping_company_id' => $company->id,
            'tracking_number' => 'AB 12/3', 'status' => 'shipped', 'delivery_mode' => $mode, 'shipped_at' => now(),
        ]);
    }

    public function test_the_admin_sets_a_tracking_link_and_the_customer_gets_a_button(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $company = ShippingCompany::create(['name' => 'الشحن السريع']);

        $this->actingAs($admin)->put(route('admin.shippingCompanies.tracking', $company), ['tracking_url' => 'https://example.test/track'])
            ->assertSessionHasErrors('tracking_url');
        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/admin/shipping-companies/{$company->id}/tracking", ['tracking_url' => 'javascript:alert(1)//{number}'])
            ->assertStatus(422);
        $this->actingAs($admin)->put(route('admin.shippingCompanies.tracking', $company), ['tracking_url' => 'https://example.test/track?n={number}'])
            ->assertSessionHasNoErrors();

        $shipment = $this->shipment($company->fresh());
        $expected = 'https://example.test/track?n=AB%2012%2F3';
        $this->assertSame($expected, $shipment->trackingUrl());

        $customer = $shipment->order->user;
        $this->actingAs($customer, 'sanctum')->getJson('/api/v1/orders/'.$shipment->order->getRouteKey())
            ->assertOk()->assertJsonPath('data.shipments.0.tracking_url', $expected);
        $this->actingAs($customer)->get(route('customer.orders.show', $shipment->order))
            ->assertOk()->assertSee($expected, false)->assertSee('تتبّع الشحنة');

        // بلا رابط = بلا زر
        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/admin/shipping-companies/{$company->id}/tracking", ['tracking_url' => null])
            ->assertOk()->assertJsonPath('data.tracking_url', null);
        $this->assertNull($shipment->fresh()->trackingUrl());
    }

    public function test_a_parcel_the_store_delivers_itself_has_no_company_link(): void
    {
        $company = ShippingCompany::create(['name' => 'الشحن السريع', 'tracking_url' => 'https://example.test/t/{number}']);

        $this->assertNull($this->shipment($company, 'self')->trackingUrl());
    }
}
