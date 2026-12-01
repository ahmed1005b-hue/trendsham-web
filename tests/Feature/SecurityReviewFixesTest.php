<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Otp;
use App\Models\Payment;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\SellerReview;
use App\Models\SellerSupportGrant;
use App\Models\SocialAccount;
use App\Models\StaffActivity;
use App\Models\User;
use App\Services\AccountClosureService;
use App\Services\SellerSupportAccess;
use App\Shipping\ParcelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * مراجعة الأمان: بيانات المقيّمين، إخراج الموظف، المتجر الموقوف، استعادة كلمة السر،
 * الدخول الاجتماعي، المسح النهائي، طلب التسجيل المعلّق، ودفعة الطلب عند البائع.
 */
class SecurityReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
    }

    private function store(string $status = 'approved'): SellerProfile
    {
        $owner = User::factory()->create(['role' => 'seller']);

        return SellerProfile::create(['user_id' => $owner->id, 'store_name' => 'S'.Str::random(4), 'status' => $status]);
    }

    private function product(SellerProfile $store): Product
    {
        $category = Category::create(['name' => 'قسم', 'slug' => 'c-'.Str::random(6)]);

        return Product::create([
            'vendor_id' => $store->id, 'category_id' => $category->id, 'name' => 'p', 'slug' => 'p-'.Str::random(6),
            'sku' => 'SKU-'.Str::random(8), 'price' => 10000, 'stock_quantity' => 5, 'status' => 'active', 'admin_approved_at' => now(),
        ]);
    }

    private function employee(): User
    {
        return User::factory()->create(['role' => 'employee', 'employee_status' => 'approved', 'status' => 'active']);
    }

    public function test_public_store_reviews_show_only_the_reviewers_first_name(): void
    {
        $store = $this->store();
        $reviewer = User::factory()->create(['first_name' => 'سارة', 'email' => 'sara@private.test', 'address' => 'شارع سري']);
        SellerReview::create(['vendor_id' => $store->id, 'user_id' => $reviewer->id, 'rating' => 5, 'comment' => 'ممتاز']);

        $response = $this->getJson("/api/v1/stores/{$store->id}/reviews")->assertOk()
            ->assertJsonPath('data.0.customer_name', 'سارة')
            ->assertJsonPath('data.0.user', ['name' => 'سارة']);

        $body = $response->getContent();
        $this->assertStringNotContainsString($reviewer->phone, $body);
        $this->assertStringNotContainsString('sara@private.test', $body);
        $this->assertStringNotContainsString('شارع سري', $body);

        $this->getJson('/api/v1/stores/'.$this->store('suspended')->id.'/reviews')->assertNotFound();
    }

    public function test_admin_removes_an_approved_employee_from_the_team_on_web_and_app(): void
    {
        $web = $this->employee();
        $web->createToken('mobile-app');
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $web->id, 'payload' => '', 'last_activity' => time()]);

        $this->actingAs($this->admin)->post(route('admin.employees.remove', $web))->assertRedirect();

        $web->refresh();
        $this->assertSame('rejected', $web->employee_status);
        $this->assertSame('suspended', $web->status);
        $this->assertSame(0, $web->tokens()->count());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $web->id)->count());
        $this->assertTrue(StaffActivity::where('action', 'team.remove')->where('subject_id', $web->id)->exists());

        $app = $this->employee();
        $this->actingAs($this->admin, 'sanctum')->postJson("/api/v1/admin/employees/{$app->id}/remove")->assertOk();
        $this->assertSame('suspended', $app->fresh()->status);

        $pending = User::factory()->create(['role' => 'employee', 'employee_status' => 'pending']);
        $this->actingAs($this->admin, 'sanctum')->postJson("/api/v1/admin/employees/{$pending->id}/remove")->assertNotFound();
    }

    public function test_removed_employee_is_thrown_out_of_an_open_store_support_session(): void
    {
        $employee = $this->employee();
        $store = $this->store();
        $grant = SellerSupportGrant::create(['seller_profile_id' => $store->id, 'granted_by' => $store->user_id]);
        $employee->removeFromTeam($this->admin);

        $this->actingAs($store->user)
            ->withSession([SellerSupportAccess::SESSION_KEY => ['grant_id' => $grant->id, 'staff_id' => $employee->id, 'store_id' => $store->id]])
            ->get(route('seller.dashboard'))
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_suspended_store_cannot_leave_suspension_through_identity_review(): void
    {
        Storage::fake('identity_documents');
        $store = $this->store('suspended');
        $document = fn () => UploadedFile::fake()->image('id.jpg');

        $this->actingAs($store->user, 'sanctum')
            ->post('/api/v1/seller/identity-document', ['identity_document' => $document()], ['Accept' => 'application/json'])
            ->assertStatus(409);
        $this->actingAs($store->user, 'sanctum')
            ->post('/api/v1/seller/application', ['store_name' => 'X', 'identity_document' => $document()], ['Accept' => 'application/json'])
            ->assertStatus(409);
        $this->actingAs($store->user)
            ->post(route('seller.identity-verification.store'), ['store_name' => 'X', 'identity_document' => $document()])
            ->assertSessionHasErrors('identity_document');
        $this->assertSame('suspended', $store->fresh()->status);

        $store->update(['identity_document_path' => UploadedFile::fake()->image('id.jpg')->store('seller-identities', 'identity_documents')]);
        $this->actingAs($this->admin)->post(route('admin.sellers.approve', $store))->assertStatus(409);
        $this->actingAs($this->admin, 'sanctum')->postJson("/api/v1/admin/sellers/{$store->id}/approve")->assertStatus(409);
        $this->actingAs($this->admin, 'sanctum')->postJson("/api/v1/admin/sellers/{$store->id}/reject", ['reason_code' => 'unclear'])->assertStatus(409);
        $this->assertSame('suspended', $store->fresh()->status);
    }

    public function test_web_email_reset_signs_out_everywhere_and_confirms_the_email(): void
    {
        $user = User::factory()->create(['email' => 'reset@example.com', 'remember_token' => 'old-remember']);
        $user->createToken('stolen');
        DB::table('password_reset_tokens')->insert(['email' => $user->email, 'token' => Hash::make('tok'), 'created_at' => now()]);

        $this->post(route('password.update'), [
            'token' => 'tok', 'email' => $user->email, 'password' => 'NewPass123!', 'password_confirmation' => 'NewPass123!',
        ])->assertRedirect(route('login'));

        $user->refresh();
        $this->assertSame(0, $user->tokens()->count());
        $this->assertNotSame('old-remember', $user->remember_token);
        $this->assertNotNull($user->email_verified_at);
    }

    public function test_web_phone_reset_revokes_app_tokens(): void
    {
        $user = User::factory()->create();
        $user->createToken('stolen');
        Cache::put('password_reset_phone_token:abc', ['phone' => $user->phone, 'expires_at' => now()->addMinutes(10)->toDateTimeString()], now()->addMinutes(10));

        $this->post(route('password.phone.update'), ['token' => 'abc', 'password' => 'NewPass123!', 'password_confirmation' => 'NewPass123!'])
            ->assertRedirect(route('login'));

        $this->assertSame(0, $user->fresh()->tokens()->count());
        $this->assertNull($user->fresh()->email_verified_at, 'رمز الهاتف لا يثبت ملكية البريد');
    }

    public function test_app_reset_follows_login_rules(): void
    {
        $suspended = User::factory()->create(['status' => 'suspended']);
        Otp::create(['phone' => $suspended->phone, 'code' => '111111', 'expires_at' => now()->addMinutes(5)]);
        $this->postJson('/api/v1/auth/reset-password', [
            'phone' => $suspended->phone, 'code' => '111111', 'password' => 'NewPass123!', 'password_confirmation' => 'NewPass123!',
        ])->assertForbidden()->assertJsonMissingPath('token');
        $this->assertSame(0, $suspended->tokens()->count());

        $resting = User::factory()->create();
        $resting->forceFill(['deactivated_at' => now()])->save();
        Otp::create(['phone' => $resting->phone, 'code' => '222222', 'expires_at' => now()->addMinutes(5)]);
        $this->postJson('/api/v1/auth/reset-password', [
            'phone' => $resting->phone, 'code' => '222222', 'password' => 'NewPass123!', 'password_confirmation' => 'NewPass123!',
        ])->assertOk()->assertJsonStructure(['token', 'notice']);
        $this->assertNull($resting->fresh()->deactivated_at);
    }

    private function fakeGoogle(): void
    {
        config(['services.google.client_id' => 'web-client.apps.googleusercontent.com', 'services.google.client_secret' => 's']);
        Http::fake(['oauth2.googleapis.com/*' => Http::response([
            'aud' => 'web-client.apps.googleusercontent.com', 'iss' => 'https://accounts.google.com', 'exp' => (string) (time() + 600),
            'sub' => 'g-77', 'email' => 'owner@example.com', 'email_verified' => 'true', 'given_name' => 'Owner',
        ])]);
    }

    public function test_google_login_does_not_take_over_an_account_with_an_unconfirmed_email(): void
    {
        $squatter = User::factory()->create(['email' => 'owner@example.com', 'password' => 'Squatter123!']);
        $this->fakeGoogle();

        $this->postJson('/api/v1/auth/social/google', ['token' => 't'])->assertStatus(409)->assertJsonMissingPath('token');
        $this->assertSame(0, SocialAccount::count());

        $squatter->forceFill(['email_verified_at' => now()])->save();
        $this->postJson('/api/v1/auth/social/google', ['token' => 't'])->assertOk()->assertJsonPath('user.id', $squatter->id);
    }

    public function test_changing_the_email_drops_its_confirmation(): void
    {
        $user = User::factory()->create(['email' => 'a@example.com']);
        $user->forceFill(['email_verified_at' => now()])->save();

        $user->update(['email' => 'b@example.com']);

        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_purge_removes_social_links_and_two_factor_secrets(): void
    {
        $user = User::factory()->create(['email' => 'gone@example.com']);
        $user->forceFill(['two_factor_secret' => 'secret', 'two_factor_recovery_codes' => 'codes', 'two_factor_confirmed_at' => now()])->save();
        SocialAccount::create(['user_id' => $user->id, 'provider' => 'google', 'provider_user_id' => 'g-1', 'email' => 'gone@example.com']);

        app(AccountClosureService::class)->purge($user);

        $this->assertSame(0, SocialAccount::count());
        $raw = DB::table('users')->find($user->id);
        $this->assertNull($raw->two_factor_secret);
        $this->assertNull($raw->two_factor_recovery_codes);
        $this->assertNull($raw->two_factor_confirmed_at);
    }

    public function test_suspended_store_cannot_add_daily_deals_on_the_website(): void
    {
        $store = $this->store('suspended');
        $product = $this->product($store);

        $this->actingAs($store->user)->post(route('seller.daily-deals.store'), [
            'product_id' => $product->id, 'discount_percentage' => 10,
            'starts_at' => now()->toDateTimeString(), 'ends_at' => now()->addDay()->toDateTimeString(),
        ])->assertForbidden();
    }

    private function registration(string $email, string $password): array
    {
        config(['sms.driver' => 'log']);

        return ['first_name' => 'A', 'last_name' => 'B', 'phone' => '+963933111222', 'email' => $email,
            'password' => $password, 'password_confirmation' => $password];
    }

    public function test_someone_registering_the_same_phone_cannot_replace_the_owners_pending_sign_up(): void
    {
        $ownerId = $this->postJson('/api/v1/auth/register', $this->registration('owner@reg.test', 'Owner1234!'))->assertOk()->json('registration_id');
        $this->postJson('/api/v1/auth/register', $this->registration('attacker@reg.test', 'Attack123!'))->assertOk();
        $this->assertNotEmpty($ownerId);

        $code = (string) Otp::latest('id')->value('code');
        $this->postJson('/api/v1/auth/register/verify', ['phone' => '+963933111222', 'code' => $code])->assertStatus(422);
        $this->postJson('/api/v1/auth/register/verify', ['registration_id' => $ownerId, 'phone' => '+963933111222', 'code' => $code])
            ->assertOk();

        $user = User::where('role', 'customer')->sole();
        $this->assertSame('owner@reg.test', $user->email);
        $this->assertTrue(Hash::check('Owner1234!', $user->password));
    }

    public function test_pending_sign_up_is_refused_when_the_phone_was_taken_meanwhile(): void
    {
        $id = $this->postJson('/api/v1/auth/register', $this->registration('late@reg.test', 'Owner1234!'))->assertOk()->json('registration_id');
        User::factory()->create(['phone' => '+963933111222']);

        $this->postJson('/api/v1/auth/register/verify', ['registration_id' => $id, 'phone' => '+963933111222', 'code' => (string) Otp::latest('id')->value('code')])
            ->assertStatus(422);
        $this->assertFalse(User::where('email', 'late@reg.test')->exists());
    }

    public function test_seller_sees_only_payment_method_and_status_of_a_shared_order(): void
    {
        $store = $this->store();
        $order = Order::create([
            'order_number' => 'TS-'.strtoupper(Str::random(6)), 'user_id' => User::factory()->create()->id,
            'status' => 'pending', 'payment_status' => 'paid', 'subtotal' => 10000, 'shipping_fee' => 0, 'discount_amount' => 0, 'total' => 10000,
            'shipping_name' => 'a', 'shipping_phone' => '0999999999', 'shipping_address' => 'b',
        ]);
        $product = $this->product($store);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'vendor_id' => $store->id,
            'product_name' => 'p', 'unit_price' => 10000, 'quantity' => 1, 'subtotal' => 10000]);
        app(ParcelService::class)->ensureFor($order);
        Payment::create(['order_id' => $order->id, 'method' => 'card', 'gateway' => 'sandbox', 'status' => 'paid',
            'amount' => 10000, 'reference' => 'SECRET-REF', 'currency' => 'SYP', 'paid_at' => now()]);

        $response = $this->actingAs($store->user, 'sanctum')->getJson("/api/v1/seller/orders/{$order->id}")->assertOk()
            ->assertJsonPath('data.payment_method', 'card');

        $this->assertStringNotContainsString('SECRET-REF', $response->getContent());
        $this->assertStringNotContainsString('sandbox', $response->getContent());
    }

    public function test_legacy_store_visit_endpoint_and_table_are_gone(): void
    {
        $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/admin/store/visit')->assertNotFound();
        $this->assertFalse(Schema::hasTable('store_visits'));
    }
}
