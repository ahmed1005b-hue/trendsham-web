<?php

namespace Tests\Feature;

use App\Coupons\Models\CouponRedemption;
use App\Models\AppNotification;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PlatformSetting;
use App\Models\ProductQuestion;
use App\Models\SellerReview;
use App\Models\Shipment;
use App\Models\ShippingCompany;
use App\Models\User;
use App\Models\WithdrawalRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\SellerCoupons\SellerCouponTestHelpers;
use Tests\TestCase;

/**
 * مراجعة التطابق بين الموقع وواجهة التطبيق: نفس القواعد والروابط والأرقام في الاثنين.
 */
class ParityReviewFixesTest extends TestCase
{
    use RefreshDatabase, SellerCouponTestHelpers;

    private function order(User $customer, array $attributes = []): Order
    {
        return Order::create($attributes + [
            'order_number' => 'TS-'.strtoupper(Str::random(6)), 'user_id' => $customer->id,
            'status' => 'pending', 'payment_status' => 'unpaid',
            'subtotal' => 20000, 'shipping_fee' => 2000, 'discount_amount' => 0, 'total' => 22000,
            'shipping_name' => 'سارة', 'shipping_phone' => '0999999999', 'shipping_address' => 'دمشق',
        ]);
    }

    /** طلب فيه طرد لكل متجر، وبندان لكل متجر. */
    private function multiStoreOrder(User $customer, array $attributes = []): array
    {
        $stores = [$this->seller(), $this->seller()];
        $order = $this->order($customer, $attributes);
        foreach ($stores as $index => $store) {
            $product = $this->product($store, 10000, 8);
            foreach ([1, 2] as $line) {
                OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'vendor_id' => $store->id,
                    'product_name' => 'منتج '.$line, 'unit_price' => 5000, 'quantity' => 1, 'subtotal' => 5000]);
            }
            Shipment::create(['order_id' => $order->id, 'seller_profile_id' => $store->id, 'status' => 'pending',
                'shipping_fee' => 1000, 'tracking_number' => 'TRK-'.$index]);
        }

        return [$order, $stores];
    }

    private function employee(): User
    {
        return User::factory()->create(['role' => 'employee', 'employee_status' => 'approved', 'status' => 'active']);
    }

    public function test_changing_the_order_status_in_the_app_keeps_each_parcel_tracking_number(): void
    {
        [$order] = $this->multiStoreOrder($this->customer());

        $this->actingAs($this->admin(), 'sanctum')
            ->putJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'processing', 'tracking_number' => 'TRK-0'])
            ->assertOk();

        $this->assertSame(['TRK-0', 'TRK-1'], $order->shipments()->orderBy('id')->pluck('tracking_number')->all());
    }

    public function test_staff_order_lists_only_the_statuses_the_server_accepts(): void
    {
        $customer = $this->customer();
        [$order] = $this->multiStoreOrder($customer);
        Payment::create(['order_id' => $order->id, 'method' => 'card', 'gateway' => 'sandbox', 'status' => 'pending',
            'amount' => $order->total, 'reference' => (string) Str::uuid(), 'currency' => 'SYP']);
        $company = ShippingCompany::create(['name' => 'كرم', 'is_active' => true]);
        $order->shipments()->first()->update(['shipping_company_id' => $company->id]);

        // طلب بطاقة لم يُدفع: لا يُجهَّز، يُلغى فقط (كان التطبيق يعرض «قيد التجهيز» فيرفضه الخادم)
        $response = $this->actingAs($this->admin(), 'sanctum')->getJson("/api/v1/admin/orders/{$order->id}")->assertOk();
        $response->assertJsonPath('data.next_statuses', ['cancelled'])
            ->assertJsonPath('data.shipments.0.next_statuses', ['cancelled'])
            ->assertJsonPath('data.shipments.0.shipping_company_id', $company->id);

        $order->update(['status' => 'shipped', 'payment_status' => 'paid']);
        $order->shipments()->update(['status' => 'shipped']);
        $this->actingAs($this->employee(), 'sanctum')->getJson("/api/v1/employee/orders/{$order->id}")
            ->assertJsonPath('data.next_statuses', ['delivered'])
            ->assertJsonPath('data.shipments.0.next_statuses', ['pending', 'processing', 'in_transit', 'delivered']);

        // الزبون لا يرى أدوات الفريق
        $this->actingAs($customer, 'sanctum')->getJson("/api/v1/orders/{$order->id}")
            ->assertJsonMissingPath('data.next_statuses')->assertJsonMissingPath('data.shipments.0.next_statuses');
    }

    public function test_a_refunded_order_is_not_shown_as_paid(): void
    {
        $customer = $this->customer();
        // دفعة قديمة بقيت «مدفوعة» وطلب رُدّ ماله: كان يظهر «مدفوع»
        $order = $this->order($customer, ['status' => 'cancelled', 'payment_status' => 'refunded']);
        Payment::create(['order_id' => $order->id, 'method' => 'card', 'gateway' => 'sandbox', 'status' => 'paid',
            'amount' => $order->total, 'reference' => (string) Str::uuid(), 'currency' => 'SYP']);

        $this->actingAs($customer, 'sanctum')->getJson("/api/v1/orders/{$order->id}")
            ->assertJsonPath('data.payment_status', 'refunded')
            ->assertJsonPath('data.payment_status_label', 'مُسترد')
            ->assertJsonPath('data.status_label', 'ملغي');
    }

    public function test_employee_product_edit_in_the_app_follows_the_website_rules(): void
    {
        $product = $this->product($this->seller(), 10000, 8);
        $product->update(['compare_at_price' => 15000]);
        $api = $this->actingAs($this->employee(), 'sanctum');
        $base = ['name' => 'منتج', 'description' => null, 'category_id' => $product->category_id];

        $api->putJson("/api/v1/employee/products/{$product->id}", $base + ['price' => 0.5, 'stock_quantity' => 8])
            ->assertStatus(422)->assertJsonValidationErrors('price');
        $api->putJson("/api/v1/employee/products/{$product->id}", $base + ['price' => 100, 'compare_at_price' => 250, 'stock_quantity' => 8])
            ->assertStatus(422)->assertJsonValidationErrors('compare_at_price');

        // بيعت قطعتان بعد أن فتح الموظف النموذج على 8: رفعها إلى 10 تعني +2 فتصبح 8، لا 10
        $product->update(['stock_quantity' => 6]);
        $api->putJson("/api/v1/employee/products/{$product->id}", $base + [
            'price' => 120, 'stock_quantity' => 10, 'stock_snapshot' => json_encode(['product' => 8]),
        ])->assertOk();

        $product->refresh();
        $this->assertSame(12000, (int) $product->price);
        $this->assertSame(15000, (int) $product->compare_at_price, 'السعر قبل الخصم يبقى إن لم يُرسل حقله');
        $this->assertSame(8, (int) $product->stock_quantity);
        $this->assertTrue(InventoryMovement::where('product_id', $product->id)->where('quantity_change', 2)->exists());
    }

    public function test_identity_is_verified_from_the_app_only_with_a_stored_document(): void
    {
        Storage::fake('identity_documents');
        $legacy = $this->seller(verified: false);

        $this->actingAs($this->admin(), 'sanctum')->postJson("/api/v1/admin/sellers/{$legacy->id}/approve")->assertStatus(422);
        $this->assertNull($legacy->fresh()->identity_verified_at);

        Storage::disk('identity_documents')->put('seller-identities/id.jpg', 'x');
        $legacy->update(['identity_document_path' => 'seller-identities/id.jpg']);
        $this->actingAs($this->admin(), 'sanctum')->postJson("/api/v1/admin/sellers/{$legacy->id}/approve")->assertOk();

        $notice = AppNotification::where('user_id', $legacy->user_id)->where('type', 'seller_approved')->sole();
        $this->assertSame(route('seller.dashboard'), $notice->link);
    }

    public function test_seller_notifications_from_the_app_link_to_the_same_pages_as_the_website(): void
    {
        $store = $this->seller();
        $product = $this->product($store);
        $customer = $this->customer();

        $this->actingAs($customer, 'sanctum')->postJson("/api/v1/products/{$product->id}/questions", ['question' => 'هل المقاس مناسب؟'])->assertCreated();
        $question = ProductQuestion::sole();
        $this->actingAs($store->user, 'sanctum')->postJson("/api/v1/seller/questions/{$question->id}/answer", ['answer' => 'نعم مناسب'])->assertOk();
        $this->assertSame(route('products.show', $product),
            AppNotification::where('user_id', $customer->id)->where('type', 'product_question_answer')->value('link'));

        $this->actingAs($this->admin(), 'sanctum')->postJson("/api/v1/admin/products/{$product->id}/approve")->assertOk();
        $this->actingAs($this->admin(), 'sanctum')->postJson("/api/v1/admin/products/{$product->id}/reject", ['rejection_note' => 'صور ناقصة'])->assertOk();

        $links = AppNotification::where('user_id', $store->user_id)->pluck('link', 'type');
        $this->assertSame(route('seller.products.index'), $links['product_approved']);
        $this->assertSame(route('seller.products.edit', $product), $links['product_rejected']);
        $this->assertSame(route('seller.questions.index'), $links['product_question']);
    }

    public function test_an_invited_seller_without_a_store_can_send_the_application_from_the_app(): void
    {
        Storage::fake('identity_documents');
        $payload = ['store_name' => 'متجر جديد', 'identity_type' => 'passport', 'identity_number' => 'N123',
            'identity_document' => UploadedFile::fake()->image('front.jpg'), 'identity_document_back' => UploadedFile::fake()->image('back.jpg')];

        $this->actingAs($this->customer(), 'sanctum')->post('/api/v1/seller-application', $payload, ['Accept' => 'application/json'])->assertForbidden();

        $invited = User::factory()->create(['role' => 'seller']);
        $this->actingAs($invited, 'sanctum')->post('/api/v1/seller-application', $payload, ['Accept' => 'application/json'])->assertOk();

        $profile = $invited->fresh()->sellerProfile;
        $this->assertSame('passport', $profile->identity_type);
        $this->assertNotNull($profile->identity_document_back_path);
    }

    public function test_store_details_from_the_app_limit_the_commercial_register_like_the_website(): void
    {
        $store = $this->seller();

        $this->actingAs($store->user, 'sanctum')->putJson('/api/v1/seller/store', ['commercial_register' => str_repeat('1', 256)])
            ->assertStatus(422)->assertJsonValidationErrors('commercial_register');
    }

    public function test_only_customers_use_the_cart_in_the_app(): void
    {
        $store = $this->seller();
        $product = $this->product($this->seller());

        $this->actingAs($store->user, 'sanctum')->postJson('/api/v1/cart', ['product_id' => $product->id, 'quantity' => 1])->assertForbidden();
        $this->actingAs($this->customer(), 'sanctum')->getJson('/api/v1/cart')->assertOk();
    }

    public function test_a_store_is_rated_once_per_order_on_the_website_and_in_the_app(): void
    {
        $customer = $this->customer();
        [$order, $stores] = $this->multiStoreOrder($customer, ['status' => 'delivered']);
        $order->shipments()->update(['status' => 'delivered']);
        [$firstLine, $secondLine] = $order->items()->where('vendor_id', $stores[0]->id)->orderBy('id')->get()->all();

        $this->actingAs($customer, 'sanctum')->getJson("/api/v1/orders/{$order->id}")
            ->assertJsonPath('data.shipments.0.can_rate_store', true)->assertJsonPath('data.shipments.0.store_rating', null);

        $this->actingAs($customer, 'sanctum')->postJson("/api/v1/order-items/{$firstLine->id}/seller-review", ['rating' => 5])->assertCreated();
        // بند آخر من نفس المتجر في نفس الطلب: لا تقييم ثانٍ
        $this->actingAs($customer, 'sanctum')->postJson("/api/v1/order-items/{$secondLine->id}/seller-review", ['rating' => 1])
            ->assertStatus(422)->assertJsonPath('message', 'لقد قيّمت هذا المتجر على هذا الطلب بالفعل.');
        $this->assertSame(1, SellerReview::where('vendor_id', $stores[0]->id)->count());

        $this->actingAs($customer, 'sanctum')->getJson("/api/v1/orders/{$order->id}")
            ->assertJsonPath('data.shipments.0.can_rate_store', false)->assertJsonPath('data.shipments.0.store_rating', 5);

        // الموقع: نموذج تقييم المتجر الثاني في صفحة الطلب
        $other = $order->items()->where('vendor_id', $stores[1]->id)->first();
        $this->actingAs($customer)->get(route('customer.orders.show', $order))
            ->assertOk()->assertSee(route('customer.store-ratings.store', $other), false)->assertSee('تقييمك للمتجر: 5/5');
        $this->actingAs($customer)->post(route('customer.store-ratings.store', $other), ['rating' => 4])->assertSessionHas('success');
        $this->actingAs($customer)->post(route('customer.store-ratings.store', $other), ['rating' => 4])->assertSessionHas('error');
        $this->assertSame(1, SellerReview::where('vendor_id', $stores[1]->id)->count());
    }

    public function test_a_question_is_marked_helpful_on_the_website(): void
    {
        $product = $this->product($this->seller());
        $question = ProductQuestion::create(['product_id' => $product->id, 'user_id' => $this->customer()->id, 'question' => 'هل يوجد لون آخر؟']);
        $customer = $this->customer();

        $this->actingAs($customer)->get(route('products.show', $product))->assertOk()->assertSee(route('customer.questions.helpful', $question), false);
        $this->actingAs($customer)->post(route('customer.questions.helpful', $question))->assertRedirect();
        $this->assertSame(1, (int) $question->fresh()->helpful_count);

        // نفس الصوت في التطبيق يقلبه
        $this->actingAs($customer, 'sanctum')->postJson("/api/v1/questions/{$question->id}/helpful")->assertJsonPath('is_helpful', false);
        $this->assertSame(0, (int) $question->fresh()->helpful_count);
    }

    public function test_the_transfer_receipt_opens_in_the_app_for_its_seller_and_the_admin_only(): void
    {
        Storage::fake('local');
        $store = $this->seller();
        Storage::disk('local')->put('withdrawal-receipts/r.pdf', '%PDF-1.4');
        $withdrawal = WithdrawalRequest::create(['vendor_id' => $store->id, 'amount' => 50000, 'status' => 'paid',
            'receipt_path' => 'withdrawal-receipts/r.pdf', 'transfer_reference' => 'TR-1']);

        $this->actingAs($store->user, 'sanctum')->get("/api/v1/withdrawals/{$withdrawal->id}/receipt")->assertOk();
        $this->actingAs($this->admin(), 'sanctum')->get("/api/v1/withdrawals/{$withdrawal->id}/receipt")->assertOk();
        $this->actingAs($this->seller()->user, 'sanctum')->getJson("/api/v1/withdrawals/{$withdrawal->id}/receipt")->assertForbidden();
    }

    public function test_seller_coupon_details_in_the_app_list_the_recent_orders(): void
    {
        $store = $this->seller();
        $campaign = $this->campaign($store);
        $buyer = $this->customer();
        $order = $this->order($buyer, ['status' => 'delivered']);
        CouponRedemption::create(['customer_coupon_id' => $this->walletCoupon($campaign, $buyer)->id, 'campaign_id' => $campaign->id, 'order_id' => $order->id, 'user_id' => $order->user_id,
            'funder' => 'seller', 'seller_profile_id' => $store->id, 'discount_amount' => 2000, 'shipping_discount' => 0, 'status' => 'applied']);

        $this->actingAs($store->user, 'sanctum')->getJson("/api/v1/seller/coupons/{$campaign->id}")->assertOk()
            ->assertJsonPath('recent_orders.0.order_number', $order->order_number)
            ->assertJsonPath('recent_orders.0.status_label', 'تم التسليم')
            ->assertJsonPath('recent_orders.0.saving', 20);
    }

    public function test_social_links_are_edited_from_the_app_with_the_website_rules(): void
    {
        $api = $this->actingAs($this->admin(), 'sanctum');
        $base = ['commission_rate' => 10, 'story_fee' => 5];

        $api->putJson('/api/v1/admin/settings', $base + ['social_tiktok' => 'https://instagram.com/x'])
            ->assertStatus(422)->assertJsonValidationErrors('social_tiktok');
        $api->putJson('/api/v1/admin/settings', $base + ['social_instagram' => 'https://instagram.com/trendsham', 'social_whatsapp' => '0912 345 678'])
            ->assertOk();

        $this->assertSame('963912345678', PlatformSetting::current()->social_whatsapp);
        $api->getJson('/api/v1/admin/settings')->assertJsonPath('social_instagram', 'https://instagram.com/trendsham')
            ->assertJsonPath('social_facebook', null);
    }

    public function test_the_checkout_summary_tells_the_app_how_many_points_are_used(): void
    {
        $customer = $this->customer();
        $this->cartLine($customer, $this->product($this->seller(), 100000));

        $this->actingAs($customer, 'sanctum')->getJson('/api/v1/checkout/summary?use_points=5')
            ->assertOk()->assertJsonPath('loyalty.points_used', 0)->assertJsonPath('loyalty.points_discount', 0);
    }

    public function test_store_rating_needs_a_delivered_order(): void
    {
        $customer = $this->customer();
        [$order] = $this->multiStoreOrder($customer, ['status' => 'shipped']);

        $this->actingAs($customer, 'sanctum')->postJson("/api/v1/order-items/{$order->items()->first()->id}/seller-review", ['rating' => 5])
            ->assertStatus(422);
        $this->assertSame(0, SellerReview::count());
    }
}
