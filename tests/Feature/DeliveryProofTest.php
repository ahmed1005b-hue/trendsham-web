<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\Shipment;
use App\Models\User;
use App\Shipping\DeliveryProof;
use App\Shipping\ParcelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** إثبات التسليم: رمز الاستلام عند الزبون، أو صورة الطرد، وإلا لا يسجّل البائع "تم التسليم". */
class DeliveryProofTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private User $customer;

    private Order $order;

    private Shipment $parcel;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->seller = User::factory()->create(['role' => 'seller', 'status' => 'active', 'first_name' => 'Nora', 'last_name' => 'Store']);
        $store = SellerProfile::create(['user_id' => $this->seller->id, 'store_name' => 'Nova Store', 'status' => 'approved', 'identity_verified_at' => now()]);
        $category = Category::create(['name' => 'Gadgets', 'slug' => 'gadgets']);
        $product = Product::create([
            'vendor_id' => $store->id, 'category_id' => $category->id, 'name' => 'Blue Mug', 'description' => 'A mug.',
            'slug' => 'blue-mug', 'sku' => 'SKU-MUG', 'price' => 10000, 'stock_quantity' => 5, 'status' => 'active', 'admin_approved_at' => now(),
        ]);
        $this->customer = User::factory()->create(['role' => 'customer', 'status' => 'active', 'first_name' => 'Sam', 'last_name' => 'Lee']);
        $this->order = Order::create([
            'order_number' => 'TS-'.Str::upper(Str::random(10)), 'user_id' => $this->customer->id, 'status' => 'shipped', 'payment_status' => 'paid',
            'subtotal' => 10000, 'shipping_fee' => 0, 'discount_amount' => 0, 'total' => 10000,
            'shipping_name' => 'Sam Lee', 'shipping_phone' => '0999999999', 'shipping_address' => 'Damascus',
        ]);
        OrderItem::create([
            'order_id' => $this->order->id, 'product_id' => $product->id, 'vendor_id' => $store->id,
            'product_name' => 'Blue Mug', 'unit_price' => 10000, 'quantity' => 1, 'subtotal' => 10000,
        ]);
        $this->parcel = Shipment::create([
            'order_id' => $this->order->id, 'seller_profile_id' => $store->id, 'delivery_mode' => 'self', 'status' => 'shipped', 'shipped_at' => now(),
        ]);
    }

    private function deliver(array $proof): TestResponse
    {
        return $this->actingAs($this->seller)
            ->from(route('seller.orders.show', $this->order))
            ->post(route('seller.orders.updateStatus', $this->order), ['status' => 'delivered', ...$proof]);
    }

    public function test_only_the_customer_sees_the_delivery_code(): void
    {
        $page = $this->actingAs($this->customer)->get(route('customer.orders.show', $this->order))->assertOk();
        $code = $this->parcel->fresh()->delivery_code;
        $this->assertMatchesRegularExpression('/^\d{4}$/', (string) $code);
        $page->assertSee($code);

        $this->actingAs($this->customer, 'sanctum')->getJson('/api/v1/orders/'.$this->order->id)
            ->assertOk()->assertJsonPath('data.shipments.0.delivery_code', $code);

        $this->actingAs($this->seller)->get(route('seller.orders.show', $this->order))->assertOk()->assertDontSee('data-delivery-code', false);
        $sellerApi = $this->actingAs($this->seller, 'sanctum')->getJson('/api/v1/seller/orders/'.$this->order->id)->assertOk();
        $this->assertStringNotContainsString('"delivery_code":"'.$code.'"', $sellerApi->getContent());
    }

    public function test_the_seller_cannot_mark_delivered_without_proof_or_with_a_wrong_code(): void
    {
        $code = app(DeliveryProof::class)->codeFor($this->parcel);
        $wrong = $code === '1111' ? '2222' : '1111';

        $this->deliver([])->assertSessionHas('error', fn ($m) => str_contains($m, 'رمز الاستلام'));
        $this->deliver(['delivery_code' => $wrong])->assertSessionHas('error', fn ($m) => str_contains($m, 'غير صحيح'));
        $this->assertSame('shipped', $this->parcel->fresh()->status);

        $this->deliver(['delivery_code' => $code])->assertSessionHas('success');
        $parcel = $this->parcel->fresh();
        $this->assertSame('delivered', $parcel->status);
        $this->assertSame(DeliveryProof::CODE, $parcel->delivery_proof);
        $this->assertSame($this->seller->id, $parcel->delivered_by);

        $this->actingAs($this->customer)->get(route('customer.orders.show', $this->order))
            ->assertSee('أعطى الزبون رمز الاستلام')->assertDontSee('data-delivery-code', false);
    }

    public function test_too_many_wrong_codes_ask_for_a_photo(): void
    {
        $code = app(DeliveryProof::class)->codeFor($this->parcel);
        $wrong = $code === '1111' ? '2222' : '1111';
        foreach (range(1, 5) as $i) {
            $this->deliver(['delivery_code' => $wrong]);
        }

        $this->deliver(['delivery_code' => $code])->assertSessionHas('error', fn ($m) => str_contains($m, 'صوّر الطرد'));
        $this->assertSame('shipped', $this->parcel->fresh()->status);
    }

    public function test_a_photo_proves_delivery_and_opens_only_by_a_signed_link(): void
    {
        $this->actingAs($this->seller, 'sanctum')
            ->post('/api/v1/seller/orders/'.$this->order->id.'/status', [
                '_method' => 'PUT', 'status' => 'delivered', 'delivery_photo' => UploadedFile::fake()->image('parcel.jpg', 600, 400),
            ], ['Accept' => 'application/json'])
            ->assertOk();
        $this->getJson('/api/v1/seller/orders/'.$this->order->id)
            ->assertOk()
            ->assertJsonPath('parcel.delivery_proof.method', DeliveryProof::PHOTO);

        $parcel = $this->parcel->fresh();
        $this->assertSame(DeliveryProof::PHOTO, $parcel->delivery_proof);
        Storage::disk('local')->assertExists($parcel->delivery_photo_path);

        $url = app(DeliveryProof::class)->photoUrl($parcel);
        $this->get($url)->assertOk();
        $this->get(route('shipments.delivery-photo', $parcel))->assertForbidden();

        $this->actingAs($this->customer)->get(route('customer.orders.show', $this->order))->assertSee('صورة الطرد عند التسليم');
    }

    public function test_platform_deliveries_are_recorded_as_staff(): void
    {
        $this->parcel->update(['delivery_mode' => 'platform']);
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->actingAs($admin);

        app(ParcelService::class)->change($this->parcel, 'delivered');

        $parcel = $this->parcel->fresh();
        $this->assertSame(DeliveryProof::STAFF, $parcel->delivery_proof);
        $this->assertSame($admin->id, $parcel->delivered_by);
    }
}
