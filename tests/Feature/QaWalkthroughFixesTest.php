<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * ما وجدته تجربة الموقع في المتصفح: منتجات الطرد الملغى معلّمة في صفحة الطلب ولا تُقيَّم،
 * الطرد لا يرجع لحالة سابقة (فلا يُلغى بعد الشحن)، نموذج المنتج يقول سبب الرفض، وأزرار الصفحات بشكل الموقع.
 */
class QaWalkthroughFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    /** @var array<int, SellerProfile> */
    private array $stores = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = User::factory()->create(['role' => 'customer']);
        foreach (['متجر الورد', 'متجر الياسمين'] as $name) {
            $seller = User::factory()->create(['role' => 'seller']);
            $this->stores[] = SellerProfile::create(['user_id' => $seller->id, 'store_name' => $name, 'status' => 'approved', 'commission_rate' => 10]);
        }
    }

    /** طلب من متجرين: طرد الأول بحالة $first والثاني ملغى. */
    private function order(string $first = 'delivered'): Order
    {
        $category = Category::create(['name' => 'قسم', 'slug' => 'c-'.Str::random(5)]);
        $order = Order::create([
            'order_number' => 'TS-'.strtoupper(Str::random(6)), 'user_id' => $this->customer->id,
            'status' => $first === 'delivered' ? 'delivered' : 'processing', 'payment_status' => 'paid',
            'subtotal' => 10000, 'shipping_fee' => 0, 'discount_amount' => 0, 'total' => 10000,
            'shipping_name' => 'x', 'shipping_phone' => '0999', 'shipping_address' => 'x',
        ]);
        foreach ($this->stores as $i => $store) {
            $product = Product::create([
                'vendor_id' => $store->id, 'category_id' => $category->id, 'name' => "منتج {$i}", 'slug' => 'p-'.Str::random(6),
                'sku' => 'S-'.Str::random(8), 'price' => 10000, 'stock_quantity' => 5, 'status' => 'active', 'admin_approved_at' => now(),
            ]);
            OrderItem::create([
                'order_id' => $order->id, 'product_id' => $product->id, 'vendor_id' => $store->id,
                'product_name' => $i === 0 ? 'كتاب وصل' : 'فرشاة ملغاة', 'unit_price' => 10000, 'quantity' => 1, 'subtotal' => 10000,
            ]);
            Shipment::create(['order_id' => $order->id, 'seller_profile_id' => $store->id, 'status' => $i === 0 ? $first : 'cancelled', 'shipping_fee' => 0]);
        }

        return $order;
    }

    public function test_items_of_a_cancelled_parcel_are_marked_and_cannot_be_reviewed(): void
    {
        $order = $this->order();
        [$delivered, $cancelled] = $order->items()->orderBy('id')->get()->all();

        $this->assertTrue($delivered->canBeReviewed());
        $this->assertFalse($cancelled->canBeReviewed());
        $this->assertSame([$this->stores[1]->id], $order->fresh()->cancelledStoreIds());

        $page = $this->actingAs($this->customer)->get(route('customer.orders.show', $order))->assertOk();
        $page->assertSee('أُلغي طرده');
        $page->assertDontSee('قيّم فرشاة ملغاة');

        $this->actingAs($this->customer, 'sanctum')->postJson("/api/v1/order-items/{$cancelled->id}/review", ['rating' => 5])
            ->assertStatus(422);
        $this->actingAs($this->customer, 'sanctum')->postJson("/api/v1/products/{$cancelled->product_id}/reviews", ['rating' => 5])
            ->assertStatus(422);
    }

    public function test_a_delivered_parcel_can_be_reviewed_before_the_rest_of_the_order_arrives(): void
    {
        $order = $this->order();
        $order->update(['status' => 'shipped']);

        $this->assertTrue($order->items()->orderBy('id')->first()->canBeReviewed());
    }

    public function test_staff_cannot_move_a_shipped_parcel_back_and_then_cancel_it(): void
    {
        $order = $this->order('shipped');
        $parcel = $order->shipments()->where('status', 'shipped')->first();
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);

        $this->actingAs($admin)->put(route('admin.shipments.update', [$order, $parcel]), ['status' => 'pending'])
            ->assertSessionHas('error');
        $this->assertSame('shipped', $parcel->fresh()->status);

        $page = $this->actingAs($admin)->get(route('admin.orders.show', $order))->assertOk();
        $page->assertDontSee('<option value="pending"', false);
        $page->assertSee('أُلغي طرده');
    }

    public function test_the_product_form_says_why_a_fake_discount_was_refused(): void
    {
        $seller = $this->stores[0]->user;
        $category = Category::create(['name' => 'قسم', 'slug' => 'c-'.Str::random(5)]);

        $this->actingAs($seller)->from(route('seller.products.create'))->post(route('seller.products.store'), [
            'name' => 'x', 'category_id' => $category->id, 'sku' => 'SKU-'.Str::random(6), 'price' => 100,
            'compare_at_price' => 500, 'stock_quantity' => 1, 'status' => 'active',
        ])->assertSessionHasErrors('compare_at_price');

        $this->actingAs($seller)->get(route('seller.products.create'))
            ->assertSee('لم يُحفظ المنتج. صحّح ما يلي:')
            ->assertSee('السعر قبل الخصم لا يزيد على ضعف السعر الحالي');
    }

    public function test_app_product_lists_name_the_store_that_sells_the_product(): void
    {
        $category = Category::create(['name' => 'قسم', 'slug' => 'c-'.Str::random(5), 'is_active' => true]);
        $product = Product::create([
            'vendor_id' => $this->stores[1]->id, 'category_id' => $category->id, 'name' => 'مطرقة', 'slug' => 'p-'.Str::random(6),
            'sku' => 'S-'.Str::random(8), 'price' => 10000, 'stock_quantity' => 5, 'status' => 'active', 'admin_approved_at' => now(),
        ]);
        $this->customer->favorites()->create(['product_id' => $product->id]);

        // كان التطبيق يكتب «تريند شام» أو اسم القسم مكان المتجر لأن هذه القوائم لا ترسله
        $this->getJson("/api/v1/categories/{$category->slug}")->assertOk()
            ->assertJsonPath('data.0.vendor.store_name', 'متجر الياسمين');
        $this->getJson('/api/v1/products')->assertOk()
            ->assertJsonPath('data.0.vendor.store_name', 'متجر الياسمين');
        $this->actingAs($this->customer, 'sanctum')->getJson('/api/v1/favorites')->assertOk()
            ->assertJsonPath('data.0.vendor.store_name', 'متجر الياسمين');
    }

    public function test_page_links_use_the_site_style(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        foreach (range(1, 25) as $i) {
            $this->order();
        }

        $this->actingAs($admin)->get(route('admin.orders.index'))
            ->assertOk()
            ->assertSee('class="pagination', false);
    }
}
