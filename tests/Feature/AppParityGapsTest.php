<?php

namespace Tests\Feature;

use App\Http\Middleware\GuardApiSupportAccess;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\SellerSupportGrant;
use App\Models\Shipment;
use App\Models\StaffActivity;
use App\Models\StaffConversation;
use App\Models\StoreShippingSetting;
use App\Models\User;
use App\Services\SellerSupportAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * التطبيق: فريق الدعم يفتح لوحة متجر بإذن البائع بتوكن محدود المدة على حساب البائع،
 * بنفس ضمانات الموقع: الإذن أولاً، المدة، المسارات المسموحة فقط، والتسجيل باسم الموظف دون أن يراه البائع.
 */
class AppParityGapsTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private SellerProfile $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seller = User::factory()->create(['role' => 'seller', 'status' => 'active']);
        $this->store = SellerProfile::create(['user_id' => $this->seller->id, 'store_name' => 'متجر النور', 'status' => 'approved']);
    }

    /** @param  list<string>|null  $sections */
    private function employee(?array $sections = ['support']): User
    {
        return User::factory()->create([
            'role' => 'employee', 'employee_status' => 'approved', 'status' => 'active', 'employee_permissions' => $sections,
        ]);
    }

    private function grant(): SellerSupportGrant
    {
        return app(SellerSupportAccess::class)->grant($this->store, $this->seller);
    }

    /** طلب بتوكن حقيقي، وكل طلب يقرأ الحساب من التوكن من جديد كالتطبيق. */
    private function api(string $token, string $method, string $uri, array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->json($method, $uri, $data);
    }

    private function enter(User $staff): string
    {
        $this->actingAs($staff, 'sanctum');
        $prefix = $staff->isAdmin() ? 'admin' : 'employee';
        $token = $this->postJson("/api/v1/$prefix/stores/{$this->store->id}/support-access")
            ->assertOk()
            ->assertJsonPath('data.store.store_name', 'متجر النور')
            ->json('data.token');
        $this->app['auth']->forgetGuards();

        return $token;
    }

    public function test_staff_open_a_store_from_the_app_only_after_the_seller_allows_it(): void
    {
        $employee = $this->employee();

        $this->actingAs($employee, 'sanctum')
            ->postJson("/api/v1/employee/stores/{$this->store->id}/support-access")->assertForbidden();
        $this->assertSame(0, PersonalAccessToken::query()->count());

        $this->grant();
        $response = $this->actingAs($employee, 'sanctum')
            ->postJson("/api/v1/employee/stores/{$this->store->id}/support-access")->assertOk();

        $this->assertNotEmpty($response->json('data.token'));
        $this->assertNotNull($response->json('data.expires_at'));
        $token = PersonalAccessToken::query()->sole();
        $this->assertSame($this->seller->id, (int) $token->tokenable_id);
        $this->assertNotNull($token->expires_at);
        $this->assertTrue(StaffActivity::where('user_id', $employee->id)->where('action', 'store.enter')->exists());

        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/stores/{$this->store->id}/support-access")->assertOk();
    }

    public function test_staff_outside_the_support_section_and_other_users_cannot_open_a_store_from_the_app(): void
    {
        $this->grant();

        $this->actingAs($this->employee(['orders']), 'sanctum')
            ->postJson("/api/v1/employee/stores/{$this->store->id}/support-access")->assertForbidden();
        $this->actingAs($this->seller, 'sanctum')
            ->postJson("/api/v1/employee/stores/{$this->store->id}/support-access")->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'customer']), 'sanctum')
            ->postJson("/api/v1/admin/stores/{$this->store->id}/support-access")->assertForbidden();

        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    public function test_inside_the_store_the_app_works_on_store_pages_and_changes_are_logged(): void
    {
        $employee = $this->employee();
        $this->grant();
        $token = $this->enter($employee);

        $this->api($token, 'GET', '/api/v1/seller/dashboard')->assertOk();
        $this->api($token, 'GET', '/api/v1/seller/products')->assertOk();

        $this->api($token, 'PUT', '/api/v1/seller/store', ['store_name' => 'متجر النور الجديد'])->assertOk();
        $this->assertSame('متجر النور الجديد', $this->store->refresh()->store_name);

        $change = StaffActivity::where('action', 'store.change')->sole();
        $this->assertSame($employee->id, $change->user_id);
        $this->assertSame($this->store->id, $change->subject_id);
        $this->assertSame('عدّل معلومات المتجر', $change->properties['what']);

        // تعديل رفضه التحقق لا يُسجَّل
        $this->api($token, 'PUT', '/api/v1/seller/store', ['store_name' => ''])->assertUnprocessable();
        $this->assertSame(1, StaffActivity::where('action', 'store.change')->count());
    }

    public function test_money_identity_account_private_chats_and_deletions_stay_closed_to_the_app_token(): void
    {
        $this->grant();
        $token = $this->enter($this->employee());
        $category = Category::create(['name' => 'قسم', 'slug' => 'c-'.Str::random(5)]);
        $product = Product::create([
            'vendor_id' => $this->store->id, 'category_id' => $category->id, 'name' => 'منتج', 'slug' => 'p-'.Str::random(8),
            'sku' => 'S-'.Str::random(8), 'price' => 1000, 'stock_quantity' => 3, 'status' => 'active', 'admin_approved_at' => now(),
        ]);

        $blocked = [
            ['GET', '/api/v1/seller/wallet'],
            ['POST', '/api/v1/seller/wallet/withdraw'],
            ['GET', '/api/v1/seller/wallet/payment-methods'],
            ['POST', '/api/v1/seller/wallet/payment-methods'],
            ['POST', '/api/v1/seller/identity-document'],
            ['GET', '/api/v1/seller/profile'],
            ['GET', '/api/v1/profile'],
            ['PUT', '/api/v1/profile/password'],
            ['GET', '/api/v1/auth/me'],
            ['GET', '/api/v1/conversations'],
            ['GET', '/api/v1/notifications'],
            ['GET', '/api/v1/seller/support'],
            ['DELETE', '/api/v1/seller/support-access'],
            ['POST', '/api/v1/seller/showcases'],
            ['DELETE', "/api/v1/seller/products/{$product->id}"],
            ['GET', '/api/v1/chat'],   // المساعد يجيب البائع عن رصيده ومحادثاته
            ['POST', "/api/v1/employee/stores/{$this->store->id}/support-access"],
        ];

        foreach ($blocked as [$method, $uri]) {
            $this->api($token, $method, $uri)->assertForbidden();
        }

        $this->assertNotNull(app(SellerSupportAccess::class)->activeGrant($this->store));   // الموظف لا يُنهي الإذن بدل البائع
        $this->assertNotNull($product->fresh());
        $this->assertSame(0, StaffActivity::where('action', 'store.change')->count());
        $this->assertSame(1, PersonalAccessToken::query()->count());   // لم يُنشئ توكناً آخر
    }

    public function test_the_app_token_expires_on_its_own(): void
    {
        $this->grant();
        $token = $this->enter($this->employee());

        $this->api($token, 'GET', '/api/v1/seller/dashboard')->assertOk();

        $this->travel((int) config('session.lifetime') + 1)->minutes();
        $this->api($token, 'GET', '/api/v1/seller/dashboard')->assertUnauthorized();
    }

    public function test_when_the_seller_ends_access_the_app_token_stops_at_once(): void
    {
        $this->grant();
        $token = $this->enter($this->employee());

        app(SellerSupportAccess::class)->revoke($this->store, $this->seller);

        $this->api($token, 'GET', '/api/v1/seller/dashboard')->assertUnauthorized();
        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    public function test_an_employee_who_leaves_the_support_section_loses_the_app_token(): void
    {
        $employee = $this->employee();
        $this->grant();
        $token = $this->enter($employee);
        $employee->forceFill(['employee_permissions' => ['orders']])->save();

        $this->api($token, 'GET', '/api/v1/seller/dashboard')
            ->assertStatus(409)
            ->assertJsonPath('code', GuardApiSupportAccess::ENDED_CODE);
        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    public function test_leaving_the_store_ends_the_app_token_but_not_the_sellers_permission(): void
    {
        $employee = $this->employee();
        $this->grant();
        $token = $this->enter($employee);

        $this->api($token, 'POST', '/api/v1/support-access/leave')->assertOk()->assertJsonPath('code', GuardApiSupportAccess::ENDED_CODE);

        $this->assertSame(0, PersonalAccessToken::query()->count());
        $this->assertTrue(StaffActivity::where('user_id', $employee->id)->where('action', 'store.leave')->exists());
        $this->assertNotNull(app(SellerSupportAccess::class)->activeGrant($this->store));
        $this->api($token, 'GET', '/api/v1/seller/dashboard')->assertUnauthorized();

        // خارج وضع الدعم لا شيء يُغلق
        $this->actingAs($employee, 'sanctum')->postJson('/api/v1/support-access/leave')->assertOk();
    }

    public function test_the_seller_sees_what_the_team_did_in_the_app_without_staff_names(): void
    {
        $employee = $this->employee();
        $employee->update(['first_name' => 'موظف', 'last_name' => 'سري']);
        $this->grant();
        $token = $this->enter($employee);
        $this->api($token, 'PUT', '/api/v1/seller/store', ['store_name' => 'متجر النور'])->assertOk();

        $this->app['auth']->forgetGuards();
        $response = $this->actingAs($this->seller, 'sanctum')->getJson('/api/v1/seller/support-access')->assertOk();

        $this->assertStringContainsString('عدّل معلومات المتجر', json_encode($response->json('data.actions'), JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('سري', $response->getContent());
    }

    public function test_every_allowed_app_route_is_a_registered_seller_route(): void
    {
        $registered = [];
        foreach (Route::getRoutes() as $route) {
            foreach ($route->methods() as $method) {
                $registered[$method.' '.$route->uri()] = true;
            }
        }

        foreach (array_keys(SellerSupportAccess::ALLOWED_API_ROUTES) as $key) {
            $this->assertArrayHasKey($key, $registered, "Allowed support route $key is not registered");
            $this->assertStringStartsWith('api/v1/seller/', explode(' ', $key, 2)[1]);
        }
    }

    public function test_seller_order_rows_carry_the_next_status_names_like_the_order_page(): void
    {
        StoreShippingSetting::create([
            'seller_profile_id' => $this->store->id, 'mode' => 'self', 'prep_days' => 1, 'delivery_days' => 1,
            'allow_pickup' => true, 'pickup_address' => 'دمشق',
        ]);
        $product = Product::create([
            'vendor_id' => $this->store->id, 'category_id' => Category::create(['name' => 'قسم', 'slug' => 'c-'.Str::random(5)])->id,
            'name' => 'منتج', 'slug' => 'p-'.Str::random(6), 'sku' => 'S-'.Str::random(8), 'price' => 10000,
            'stock_quantity' => 8, 'status' => 'active', 'admin_approved_at' => now(),
        ]);
        $order = Order::create([
            'order_number' => 'TS-'.strtoupper(Str::random(6)), 'user_id' => User::factory()->create(['role' => 'customer'])->id,
            'status' => 'processing', 'payment_status' => 'unpaid',
            'subtotal' => 10000, 'shipping_fee' => 0, 'discount_amount' => 0, 'total' => 10000,
            'shipping_name' => 'سارة', 'shipping_phone' => '0933111222', 'shipping_address' => 'دمشق',
        ]);
        OrderItem::create([
            'order_id' => $order->id, 'product_id' => $product->id, 'vendor_id' => $this->store->id,
            'product_name' => 'منتج', 'unit_price' => 10000, 'quantity' => 1, 'subtotal' => 10000,
        ]);
        Payment::create(['order_id' => $order->id, 'method' => 'cash_on_delivery', 'status' => 'pending', 'amount' => 10000]);
        Shipment::create([
            'order_id' => $order->id, 'seller_profile_id' => $this->store->id, 'status' => 'processing', 'delivery_mode' => 'pickup',
            'shipping_fee' => 0, 'shipping_cost' => 0, 'cod_amount' => 10000,
        ]);

        $this->actingAs($this->seller, 'sanctum')->getJson('/api/v1/seller/orders')
            ->assertOk()
            ->assertJsonPath('data.0.parcel_status_label', 'قيد التجهيز')
            ->assertJsonPath('data.0.next_status_labels.shipped', Shipment::PICKUP_READY);
    }

    public function test_support_conversations_in_the_app_show_whether_the_store_is_open_to_the_team(): void
    {
        $employee = $this->employee();
        $conversation = StaffConversation::create([
            'vendor_id' => $this->store->id, 'staff_id' => $employee->id, 'subject' => 'مشكلة في الشحن', 'status' => 'open',
        ]);

        $this->actingAs($employee, 'sanctum')->getJson("/api/v1/employee/support/{$conversation->id}")
            ->assertOk()
            ->assertJsonPath('conversation.vendor_id', $this->store->id)
            ->assertJsonPath('conversation.store_access.active', false);

        $this->grant();
        $this->getJson("/api/v1/employee/support/{$conversation->id}")->assertJsonPath('conversation.store_access.active', true);
        $this->getJson('/api/v1/employee/support')->assertJsonPath('conversations.0.store_access', true);
    }
}
