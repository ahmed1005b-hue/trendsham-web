<?php

namespace Tests\Feature;

use App\GiftCards\GiftCardService;
use App\Models\AppNotification;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\SellerProfile;
use App\Models\User;
use App\Returns\Models\ReturnRequest;
use App\Services\PayoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * مراجعة المحفظة والحساب: حساب الاستلام لا يُضاف دون كلمة السر ويُنبَّه البائع، الموافقة على السحب
 * تعيد فحص المتاح، البريد لا يتغيّر دون كلمة السر، ولا يُحذف حساب عليه مال معلّق أو رصيد دون تنازل.
 */
class WalletAccountReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Secret-pass-123';

    private function seller(): array
    {
        $user = User::factory()->create(['role' => 'seller', 'password' => self::PASSWORD]);
        $vendor = SellerProfile::create(['user_id' => $user->id, 'store_name' => 'متجر الورد', 'status' => 'approved', 'commission_rate' => 10]);

        return [$user, $vendor];
    }

    private function methodData(array $extra = []): array
    {
        return $extra + ['type' => 'bank_card', 'provider' => 'بنك سوريا', 'account_number' => '4111111111111111', 'account_holder_name' => 'أحمد البائع'];
    }

    public function test_a_payout_account_needs_the_password_and_the_seller_is_alerted(): void
    {
        [$user, $vendor] = $this->seller();

        $this->actingAs($user)->post(route('seller.wallet.payment-methods.add'), $this->methodData())
            ->assertSessionHasErrors('current_password');
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/seller/wallet/payment-methods', $this->methodData(['current_password' => 'wrong']))
            ->assertStatus(422)->assertJsonValidationErrors('current_password');
        $this->assertSame(0, PaymentMethod::count());

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/seller/wallet/payment-methods', $this->methodData(['current_password' => self::PASSWORD]))
            ->assertCreated();

        $alert = AppNotification::where('user_id', $user->id)->where('type', 'payout_method_changed')->sole();
        $this->assertStringContainsString('1111', $alert->body);
        $this->assertStringNotContainsString('4111111111111111', $alert->body);
    }

    public function test_approval_rechecks_what_is_available_and_flags_a_new_account(): void
    {
        [$user, $vendor] = $this->seller();
        $method = app(PayoutService::class)->addMethod($vendor, $this->methodData(['current_password' => self::PASSWORD]));
        $vendor->walletOrCreate()->applyTransaction('credit', 2000000, 'adjustment');
        $withdrawal = app(PayoutService::class)->request($vendor, 20000);

        $this->assertTrue($withdrawal->fresh()->methodRecentlyAdded());
        $this->assertTrue($withdrawal->fresh()->toAdminArray()['method_recently_added']);

        // بعد الطلب صار المتاح أقل (مثلاً أرباح جديدة محجوزة بمدة الإرجاع ومبلغ نقدي حصّله البائع)
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $payouts = $this->partialMock(PayoutService::class, fn ($mock) => $mock->shouldReceive('available')->andReturn(-1500000));
        try {
            $payouts->approve($withdrawal, $admin);
            $this->fail('expected the approval to be refused');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $this->assertSame('pending', $withdrawal->fresh()->status);
        $this->assertSame(2000000, (int) $vendor->walletOrCreate()->fresh()->balance);
        $method->refresh();
    }

    public function test_the_email_changes_only_with_the_current_password(): void
    {
        $user = User::factory()->create(['role' => 'customer', 'password' => self::PASSWORD, 'email' => 'old@example.test']);
        $profile = ['first_name' => 'سارة', 'last_name' => 'أحمد', 'email' => 'thief@example.test'];

        $this->actingAs($user)->put(route('profile.update'), $profile)->assertSessionHasErrors('email_password');
        $this->actingAs($user, 'sanctum')->putJson('/api/v1/profile', $profile)->assertStatus(422)->assertJsonValidationErrors('current_password');
        $this->assertSame('old@example.test', $user->fresh()->email);

        // بقية البيانات تُعدَّل دون كلمة السر ما دام البريد كما هو
        $this->actingAs($user)->put(route('profile.update'), ['email' => 'old@example.test'] + $profile)->assertSessionHasNoErrors();

        $this->actingAs($user, 'sanctum')->putJson('/api/v1/profile', ['current_password' => self::PASSWORD] + $profile)->assertOk();
        $this->assertSame('thief@example.test', $user->fresh()->email);
    }

    public function test_an_account_with_money_on_the_way_or_a_balance_is_not_deleted_silently(): void
    {
        $user = User::factory()->create(['role' => 'customer']);
        $order = Order::create([
            'order_number' => 'TS-'.strtoupper(Str::random(6)), 'user_id' => $user->id, 'status' => 'delivered', 'payment_status' => 'paid',
            'subtotal' => 10000, 'shipping_fee' => 0, 'discount_amount' => 0, 'total' => 10000,
            'shipping_name' => 'x', 'shipping_phone' => '0999', 'shipping_address' => 'x',
        ]);
        $seller = $this->seller()[1];
        $return = ReturnRequest::create(['number' => 'R-1', 'order_id' => $order->id, 'user_id' => $user->id, 'seller_profile_id' => $seller->id,
            'status' => 'received', 'reason' => 'damaged', 'refund_amount' => 10000, 'shipping_refund' => 0]);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/profile/account/delete', ['confirm' => 'حذف'])
            ->assertStatus(422)->assertJsonPath('message', 'لديك طلب إرجاع لم يكتمل بعد. انتظر حتى يُسترد مالك ثم احذف حسابك.');

        $return->update(['status' => 'refunded']);
        Payment::create(['order_id' => $order->id, 'method' => 'card', 'status' => 'duplicate', 'amount' => 10000, 'reference' => (string) Str::uuid()]);
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/profile/account/delete', ['confirm' => 'حذف'])->assertStatus(422);
        Payment::where('status', 'duplicate')->update(['status' => 'refunded']);

        $this->partialMock(GiftCardService::class, fn ($mock) => $mock->shouldReceive('balance')->andReturn(5000));
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/profile/account')->assertJsonPath('data.balance_warning', fn ($text) => str_contains($text, '50 ل.س'));
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/profile/account/delete', ['confirm' => 'حذف'])->assertStatus(422);
        $this->assertNull($user->fresh()->deletion_requested_at);

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/profile/account/delete', ['confirm' => 'حذف', 'forfeit_balance' => true])
            ->assertOk()->assertJsonPath('result', 'scheduled');
    }
}
