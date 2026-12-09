<?php

namespace Tests\Feature;

use App\Http\Middleware\ExtendAppToken;
use App\Models\ProductQuestion;
use App\Models\User;
use App\Referrals\Models\Referral;
use App\Referrals\ReferralService;
use App\Returns\Models\ReturnEvent;
use App\Services\PayoutService;
use App\Showcases\InsufficientBalanceException;
use App\Showcases\WalletBridge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/**
 * تقوية الأمان بعد الفحص الشامل: الرمز الثاني للموظف، أقسام الموظف الجديد، مهلة دخول التطبيق،
 * دفع مساحات العرض من المتاح فقط، سحب مكافأة الدعوة بالإرجاع الجزئي، الاسم الأول بالأسئلة، وصور الإرجاع الخاصة.
 */
class SecurityHardeningTest extends TestCase
{
    use BuildsTenants;
    use RefreshDatabase;

    private function employee(): User
    {
        return User::factory()->create(['role' => 'employee', 'status' => 'active', 'employee_status' => 'approved']);
    }

    public function test_employee_must_set_up_two_factor_before_working(): void
    {
        config(['security.admin_two_factor_required' => true]);
        $employee = $this->employee();

        $this->actingAs($employee)->get(route('employee.dashboard'))
            ->assertRedirect(route('admin.security.two-factor'));
        $this->actingAs($employee)->get(route('admin.security.two-factor'))
            ->assertOk();
        $this->actingAs($employee)->get(route('staff.work'))->assertRedirect(route('admin.security.two-factor'));

        $this->actingAs($employee, 'sanctum')->getJson('/api/v1/employee/dashboard')
            ->assertForbidden()->assertJsonPath('code', 'two_factor_setup_required');
        $this->actingAs($employee, 'sanctum')->getJson('/api/v1/admin/security/two-factor')
            ->assertOk()->assertJsonPath('required', true);
    }

    public function test_a_newly_approved_employee_starts_without_sections(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $pending = User::factory()->create(['role' => 'employee', 'status' => 'active', 'employee_status' => 'pending']);

        $this->actingAs($admin)->post(route('admin.employees.approve', $pending))->assertRedirect();

        $pending->refresh();
        $this->assertSame([], $pending->employeeSections());
        $this->assertFalse($pending->canWorkOn('orders'));
        $this->actingAs($pending)->get(route('employee.dashboard'))->assertOk()->assertSee('data-no-sections', false);
    }

    public function test_app_login_expires_after_long_inactivity_and_use_extends_it(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'status' => 'active']);
        $plain = $customer->createToken(ExtendAppToken::TOKEN_NAME)->plainTextToken;
        $token = PersonalAccessToken::findToken($plain);

        $this->withToken($plain)->getJson('/api/v1/auth/me')->assertOk();
        $this->assertTrue($token->fresh()->expires_at->between(now()->addDays(ExtendAppToken::IDLE_DAYS - 1), now()->addDays(ExtendAppToken::IDLE_DAYS + 1)));

        $token->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->app['auth']->forgetGuards();
        $this->withToken($plain)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_showcase_fees_cannot_use_earnings_held_for_returns(): void
    {
        $tenant = $this->tenant('w');
        $wallet = $tenant['store']->walletOrCreate();
        $wallet->forceFill(['balance' => 100_000])->save();
        $this->mock(PayoutService::class, fn ($mock) => $mock->shouldReceive('available')->andReturn(5_000));

        $bridge = app(WalletBridge::class);
        $this->assertSame(50.0, $bridge->balance($tenant['seller']));

        $this->expectException(InsufficientBalanceException::class);
        $bridge->debit($tenant['seller'], 100, 'showcase_booking');
    }

    public function test_partial_return_below_the_minimum_takes_the_referral_reward_back(): void
    {
        config(['referral.min_order' => 8_000]);
        $tenant = $this->tenant('r');
        $inviter = User::factory()->create(['role' => 'customer']);
        $referral = Referral::create([
            'referrer_id' => $inviter->id, 'referee_id' => $tenant['customer']->id, 'status' => Referral::REWARDED,
            'order_id' => $tenant['order']->id, 'referee_points' => 0, 'referrer_points' => 0, 'rewarded_at' => now(),
        ]);
        $service = app(ReferralService::class);

        // لا شيء أُرجع بعد: يبقى
        $service->reverseIfKeptBelowMinimum($tenant['order']);
        $this->assertSame(Referral::REWARDED, $referral->fresh()->status);

        // أُرجع ما قيمته 10000 من طلب 10000: نزل تحت الحد
        $tenant['returnRequest']->items()->update(['settled_at' => now()]);
        $service->reverseIfKeptBelowMinimum($tenant['order']);
        $this->assertSame(Referral::REVERSED, $referral->fresh()->status);
    }

    public function test_product_questions_show_only_the_first_name(): void
    {
        $tenant = $this->tenant('q');
        $tenant['customer']->forceFill(['first_name' => 'سارة', 'last_name' => 'الخطيب'])->save();
        ProductQuestion::whereKey($tenant['question']->id)->update(['user_id' => $tenant['customer']->id]);

        $this->getJson("/api/v1/products/{$tenant['product']->id}/questions")->assertOk()
            ->assertJsonPath('data.0.asker_name', 'سارة');
        $this->get(route('products.show', $tenant['product']->slug))->assertOk()->assertDontSee('الخطيب');
    }

    public function test_return_photos_are_private_and_open_only_with_a_signed_link(): void
    {
        Storage::fake(ReturnEvent::PHOTO_DISK);
        Storage::disk(ReturnEvent::PHOTO_DISK)->put('returns/proof.jpg', 'jpeg-bytes');
        $tenant = $this->tenant('p');
        $event = $tenant['returnRequest']->events()->create([
            'actor_id' => $tenant['customer']->id, 'actor_role' => 'customer', 'type' => 'requested', 'photos' => ['returns/proof.jpg'],
        ]);

        [$url] = $event->photoUrls();
        $this->get($url)->assertOk();
        $this->get(route('returns.photo', ['event' => $event->id, 'index' => 0]))->assertForbidden();
        $this->get(URL::temporarySignedRoute('returns.photo', now()->addMinute(), ['event' => $event->id, 'index' => 3]))->assertNotFound();
    }
}
