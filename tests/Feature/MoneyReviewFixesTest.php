<?php

namespace Tests\Feature;

use App\Accounting\LedgerType;
use App\Coupons\CouponRedeemer;
use App\Coupons\Models\CouponCampaign;
use App\Coupons\Models\CouponRedemption;
use App\Coupons\Models\CustomerCoupon;
use App\Documents\DocumentSnapshots;
use App\GiftCards\GiftCardService;
use App\Loyalty\LoyaltyLedger;
use App\Loyalty\Models\LoyaltyTransaction;
use App\Models\AppNotification;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PlatformSetting;
use App\Models\SellerProfile;
use App\Models\SellerStatement;
use App\Models\Shipment;
use App\Models\StoreShippingSetting;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WithdrawalRequest;
use App\Payments\Payouts\PayoutResult;
use App\Referrals\Models\Referral;
use App\Returns\ReturnService;
use App\Services\AdminAnalyticsService;
use App\Services\CustomerOrderCanceller;
use App\Services\LedgerService;
use App\Services\OrderRefundCanceller;
use App\Services\PayoutService;
use App\Services\SellerAnalyticsService;
use App\Services\StatementService;
use App\Shipping\ParcelService;
use App\Shipping\ShippingDebt;
use App\Shipping\ShippingQuote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Loyalty\LoyaltyTestHelpers;
use Tests\TestCase;

/**
 * مراجعة مسارات المال: إلغاء الطرود ورفضها، الدفع عند الاستلام، المرتجعات، الكوبونات والنقاط،
 * الفاتورة، التحليلات، ورسوم الستوري والتسويات في الدفتر. المبالغ بالقروش (×100).
 */
class MoneyReviewFixesTest extends TestCase
{
    use LoyaltyTestHelpers, RefreshDatabase;

    private User $admin;

    private User $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->buyer = $this->customer(['first_name' => 'سارة']);
    }

    /**
     * طلب فيه طرد لكل قيمة في $values (بند واحد بلا خصم، وأجرة شحن $fee لكل طرد).
     *
     * @param  list<int>  $values
     * @return array{0: Order, 1: list<SellerProfile>, 2: list<Shipment>}
     */
    private function multiOrder(array $values, array $attributes = [], int $fee = 0, string $parcelStatus = 'pending'): array
    {
        $subtotal = array_sum($values);
        $order = Order::create($attributes + [
            'order_number' => 'TS-'.Str::upper(Str::random(6)), 'user_id' => $this->buyer->id,
            'status' => 'pending', 'payment_status' => 'unpaid',
            'subtotal' => $subtotal, 'shipping_fee' => $fee * count($values), 'discount_amount' => 0,
            'total' => $subtotal + $fee * count($values),
            'shipping_name' => 'سارة', 'shipping_phone' => '0999999999', 'shipping_address' => 'دمشق',
        ]);
        $vendors = [];
        $parcels = [];
        foreach ($values as $value) {
            $vendor = $this->vendor();
            $product = $this->product($vendor, $value);
            OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'vendor_id' => $vendor->id,
                'product_name' => 'منتج', 'unit_price' => $value, 'quantity' => 1, 'subtotal' => $value]);
            $vendors[] = $vendor;
            $parcels[] = Shipment::create(['order_id' => $order->id, 'seller_profile_id' => $vendor->id, 'status' => $parcelStatus,
                'shipping_fee' => $fee, 'shipping_cost' => $fee, 'delivery_mode' => 'platform']);
        }

        return [$order->fresh(), $vendors, $parcels];
    }

    private function pay(Order $order, string $method = 'card', string $status = 'paid'): Payment
    {
        if ($status === 'paid') {
            $order->update(['payment_status' => 'paid']);
        }

        return Payment::create(['order_id' => $order->id, 'method' => $method, 'gateway' => 'sandbox', 'status' => $status,
            'amount' => $order->total, 'reference' => (string) Str::uuid(), 'currency' => 'SYP']);
    }

    private function cancelParcel(Shipment $parcel): void
    {
        app(ParcelService::class)->change($parcel, 'cancelled');
    }

    private function giftBalance(): int
    {
        return app(GiftCardService::class)->balance($this->buyer->id);
    }

    // ───── 1) إلغاء طرود من طلب مدفوع ─────

    public function test_each_cancelled_parcel_of_a_paid_card_order_is_returned_in_full(): void
    {
        [$order, , $parcels] = $this->multiOrder([10000, 10000, 10000, 10000], ['status' => 'paid']);
        $this->pay($order);

        $this->cancelParcel($parcels[0]);
        $this->cancelParcel($parcels[1]);
        $this->cancelParcel($parcels[2]);

        $this->assertSame([10000, 10000, 10000], array_map(fn ($p) => (int) $p->fresh()->refund_amount, array_slice($parcels, 0, 3)));
        $this->assertSame(30000, $this->giftBalance());
        $this->assertSame(10000, (int) $order->fresh()->total, 'ما بقي على البطاقة = الطرد المفتوح');
    }

    public function test_a_card_and_gift_order_gets_back_exactly_what_was_paid(): void
    {
        [$order, , $parcels] = $this->multiOrder([10000, 10000, 10000, 10000], ['status' => 'paid', 'gift_balance_used' => 10000, 'total' => 30000]);
        $this->pay($order);

        $this->cancelParcel($parcels[0]);
        $this->cancelParcel($parcels[1]);
        $this->assertSame(20000, $this->giftBalance());
        $this->assertSame(20000, (int) $order->fresh()->total);

        $toCard = app(OrderRefundCanceller::class)->cancel($this->admin, $order->fresh(), 'طلب الزبون', 'card');

        $this->assertSame(20000, $toCard);
        $this->assertSame(20000, $this->giftBalance(), 'رصيد الهدايا أُعيد كله مع أول طرد، فلا يُعاد مرة ثانية');
    }

    // ───── 2) الدفع عند الاستلام بعد إلغاء طرد ─────

    public function test_cash_to_collect_is_spread_again_after_the_carrier_parcel_is_cancelled(): void
    {
        [$order, , $parcels] = $this->multiOrder([10000, 5000], ['points_discount' => 10000, 'total' => 5000]);
        $parcels[1]->update(['delivery_mode' => 'self']);
        $this->pay($order, 'cash_on_delivery', 'pending');
        app(ParcelService::class)->assignCashToCollect($order);
        $this->assertSame(5000, (int) $parcels[1]->fresh()->cod_amount);

        $this->cancelParcel($parcels[0]);

        $this->assertSame(0, (int) $order->fresh()->total);
        $this->assertSame(0, (int) $parcels[1]->fresh()->cod_amount, 'النقاط تغطي الطرد الباقي، فلا يُحصَّل شيء');
    }

    // ───── 3) رفض الاستلام في طلب مدفوع ─────

    public function test_refusing_the_only_parcel_of_a_paid_order_queues_the_card_refund_minus_shipping(): void
    {
        [$order, , $parcels] = $this->multiOrder([10000], ['status' => 'shipped'], 1500, 'shipped');
        $payment = $this->pay($order);

        $debt = app(ShippingDebt::class)->recordRefusal($parcels[0]);

        $this->assertSame(0, $debt);
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('duplicate', $payment->fresh()->status);
        $this->assertSame(10000, (int) $payment->fresh()->amount);
        $this->assertTrue(AppNotification::where('user_id', $this->admin->id)->where('type', 'payment_duplicate')->exists());
        $this->actingAs($this->admin)->get(route('admin.payments.refunds'))->assertOk()
            ->assertSee($order->order_number)->assertSee('رفض الزبون استلام طلب مدفوع');
    }

    public function test_refusing_one_parcel_of_a_paid_order_keeps_its_shipping(): void
    {
        [$order, , $parcels] = $this->multiOrder([10000, 10000], ['status' => 'shipped'], 1000, 'shipped');
        $this->pay($order);

        $debt = app(ShippingDebt::class)->recordRefusal($parcels[0]);

        $this->assertSame(0, $debt);
        $this->assertSame(10000, (int) $parcels[0]->fresh()->refund_amount, 'ثمن الطرد ناقص أجرة شحنه');
        $this->assertSame(10000, $this->giftBalance());
        $this->assertSame(11000, (int) $order->fresh()->total);
    }

    // ───── 4) تأكيد الدفع قبل التسليم ─────

    public function test_marking_a_cod_order_paid_clears_the_cash_to_collect(): void
    {
        [$order, , $parcels] = $this->multiOrder([10000], [], 1500);
        $this->pay($order, 'cash_on_delivery', 'pending');
        $parcels[0]->update(['cod_amount' => 11500]);

        $this->actingAs($this->admin)->post(route('admin.payments.markPaid', $order))->assertRedirect();

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame(0, (int) $parcels[0]->fresh()->cod_amount);
    }

    // ───── 5) إلغاءان متزامنان لطردين من طلب مدفوع ─────

    public function test_two_parcel_cancels_at_once_never_cancel_a_whole_paid_order(): void
    {
        [$order, , $parcels] = $this->multiOrder([10000, 10000], ['status' => 'paid']);
        $this->pay($order);

        // يحاكي إلغاء الطرد الآخر في نفس اللحظة: يتم بعد الفحص الأول وقبل القفل
        $raced = false;
        Order::retrieved(function () use (&$raced, $parcels) {
            if (! $raced) {
                $raced = true;
                DB::table('shipments')->where('id', $parcels[0]->id)->update(['status' => 'cancelled']);
            }
        });

        $done = app(CustomerOrderCanceller::class)->cancelParcel($order, $parcels[1]);

        $this->assertFalse($done);
        $this->assertSame('pending', $parcels[1]->fresh()->status);
        $this->assertNotSame('cancelled', $order->fresh()->status);
    }

    // ───── 6 و7) إرجاع كامل بعد إلغاء طرد ─────

    public function test_a_full_return_after_a_parcel_cancel_counts_as_full_and_takes_back_the_referral_reward(): void
    {
        [$order, $vendors, $parcels] = $this->multiOrder([10000, 10000]);
        $this->cancelParcel($parcels[1]);
        $order->fresh()->changeStatus('delivered');
        $referrer = $this->customer();
        $referral = Referral::create(['referrer_id' => $referrer->id, 'referee_id' => $this->buyer->id, 'status' => Referral::REWARDED,
            'order_id' => $order->id, 'referrer_points' => 100, 'referee_points' => 50, 'rewarded_at' => now()]);

        $line = $order->items()->where('vendor_id', $vendors[0]->id)->firstOrFail();
        $service = app(ReturnService::class);
        $request = $service->create($this->buyer, $order->fresh(), [$line->id => 1], 'changed_mind', null);
        $request = $service->sellerApprove($vendors[0], $request);
        $service->confirmReceived($vendors[0]->user, $request);

        $this->assertSame(Referral::REVERSED, $referral->fresh()->status);
        $this->assertTrue(LoyaltyTransaction::where('user_id', $referrer->id)->where('type', LoyaltyTransaction::REFERRAL_REVERSE)->exists());
    }

    // ───── 8) رسم الستوري في الدفتر + EXTRA B التسوية اليدوية تحرك المحفظة ─────

    public function test_the_story_fee_is_posted_to_the_ledger_on_web_and_app(): void
    {
        Storage::fake('public');
        PlatformSetting::updateOrCreate([], ['story_fee' => 1000, 'commission_rate' => 5]);
        $vendor = $this->vendor();
        Wallet::create(['vendor_id' => $vendor->id, 'balance' => 5000]);

        $this->actingAs($vendor->user)->post(route('seller.stories.store'), ['image' => UploadedFile::fake()->image('s.jpg', 300, 600)])->assertRedirect();
        $this->actingAs($vendor->user, 'sanctum')->postJson('/api/v1/seller/stories', ['image' => UploadedFile::fake()->image('s.jpg', 300, 600)])->assertCreated();

        $entries = LedgerEntry::where('seller_id', $vendor->user_id)->where('entry_type', LedgerType::STORY_FEE)->get();
        $this->assertCount(2, $entries);
        $this->assertEqualsWithDelta(10.0, (float) $entries[0]->debit, 0.001);
        $this->assertSame('story', $entries[0]->source_type);
        $this->assertSame(3000, (int) $vendor->wallet()->value('balance'));
    }

    public function test_a_manual_adjustment_moves_the_seller_wallet_too(): void
    {
        $vendor = $this->vendor();
        Wallet::create(['vendor_id' => $vendor->id, 'balance' => 0]);

        $this->actingAs($this->admin, 'sanctum')->postJson("/api/v1/admin/accounting/sellers/{$vendor->user_id}/adjustments", [
            'direction' => 'credit', 'amount' => 25, 'reason' => 'تعويض عن طرد تالف',
        ])->assertOk();
        $this->assertSame(2500, (int) $vendor->wallet()->value('balance'));

        app(LedgerService::class)->adjustment($vendor->user_id, 'debit', 5, 'خصم غرامة تأخير', $this->admin->id);
        $this->assertSame(2000, (int) $vendor->wallet()->value('balance'));
        $this->assertEqualsWithDelta(20.0, (float) DB::table('seller_accounts')->where('seller_id', $vendor->user_id)->value('balance'), 0.001);
    }

    // ───── 9) الاستلام من المحل ─────

    public function test_pickup_needs_a_verified_store_below_the_debt_limit(): void
    {
        $vendor = $this->vendor();
        StoreShippingSetting::create(['seller_profile_id' => $vendor->id, 'allow_pickup' => true, 'pickup_address' => 'دمشق - الحمرا']);
        $product = $this->product($vendor, 10000);
        $items = collect([(object) ['product' => $product, 'quantity' => 1, 'subtotal' => 10000]]);
        $canPickup = fn () => app(ShippingQuote::class)->quote($items, 'home', null, [$vendor->id])['parcels'][0];

        $this->assertFalse($canPickup()['can_pickup']);
        $this->assertSame('platform', $canPickup()['mode']);

        $vendor->update(['identity_verified_at' => now()]);
        $this->assertTrue($canPickup()['can_pickup']);
        $this->assertSame('pickup', $canPickup()['mode']);
    }

    // ───── 10) الفاتورة ─────

    public function test_invoice_lines_add_up_to_the_total_and_skip_cancelled_parcels(): void
    {
        [$order, $vendors, $parcels] = $this->multiOrder([10000, 5000], [
            'points_discount' => 2000, 'gift_balance_used' => 3000, 'shipping_debt_charged' => 1500,
            'total' => 15000 - 2000 - 3000 + 1500,
        ]);
        $this->cancelParcel($parcels[1]);

        [, $details] = DocumentSnapshots::invoice($order->fresh());
        $total = (int) $order->fresh()->total;

        $this->assertCount(1, $details['items']);
        $this->assertSame($total, $details['subtotal'] - $details['discount'] + $details['shipping'] + $details['shipping_debt']
            - $details['points_discount'] - $details['gift_balance']);
    }

    // ───── 11) الكوبون والنقاط عند إلغاء طرد ─────

    public function test_the_coupon_comes_back_when_its_only_covered_parcel_is_cancelled(): void
    {
        [$order, $vendors, $parcels] = $this->multiOrder([10000, 10000]);
        $campaign = CouponCampaign::create(['funder' => 'platform', 'title' => 'خصم', 'type' => 'fixed', 'value' => 1000, 'scope' => 'all',
            'audience' => 'collectable', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(14), 'per_customer_limit' => 1, 'status' => 'active', 'redeemed_count' => 1]);
        $coupon = CustomerCoupon::create(['campaign_id' => $campaign->id, 'user_id' => $this->buyer->id, 'status' => 'used', 'used_at' => now(), 'source' => 'collect']);
        $redemption = CouponRedemption::create(['customer_coupon_id' => $coupon->id, 'campaign_id' => $campaign->id, 'order_id' => $order->id,
            'user_id' => $this->buyer->id, 'funder' => 'platform', 'discount_amount' => 1000, 'shipping_discount' => 0, 'status' => 'applied']);
        $order->update(['customer_coupon_id' => $coupon->id, 'discount_amount' => 1000, 'total' => 19000]);
        $order->items()->where('vendor_id', $vendors[0]->id)->update(['discount_amount' => 1000, 'discount_funder' => 'platform']);

        $this->cancelParcel($parcels[0]);

        $this->assertSame('reversed', $redemption->fresh()->status);
        $this->assertSame('available', $coupon->fresh()->status);
    }

    public function test_points_beyond_what_is_left_in_the_order_go_back_to_the_customer(): void
    {
        $this->grant($this->buyer, 1000);
        [$order, , $parcels] = $this->multiOrder([10000, 5000], ['points_discount' => 10000, 'points_redeemed' => 1000, 'total' => 5000]);
        app(LoyaltyLedger::class)->debit($this->buyer->id, LoyaltyTransaction::REDEEM_CHECKOUT, 1000, orderId: $order->id, onceKey: 'redeem_checkout:'.$order->id);

        $this->cancelParcel($parcels[0]);

        $this->assertSame(500, $this->balance($this->buyer));
        $this->assertSame(5000, (int) $order->fresh()->points_discount);
        $this->assertLedgerConsistent($this->buyer);

        $order->fresh()->changeStatus('cancelled');
        $this->assertSame(1000, $this->balance($this->buyer), 'إلغاء الطلب كله يعيد الباقي فقط');
        $this->assertLedgerConsistent($this->buyer);
    }

    // ───── 12) كوبون نقاط يعود منتهياً ─────

    public function test_an_expired_points_coupon_returned_by_a_cancel_gives_its_points_back(): void
    {
        $this->grant($this->buyer, 300);
        [$order] = $this->multiOrder([10000]);
        $campaign = CouponCampaign::create(['funder' => 'platform', 'title' => 'نقاط', 'type' => 'fixed', 'value' => 3000, 'scope' => 'all',
            'audience' => 'specific', 'starts_at' => now()->subMonth(), 'per_customer_limit' => 100, 'status' => 'active', 'trigger' => 'loyalty_points']);
        $coupon = CustomerCoupon::create(['campaign_id' => $campaign->id, 'user_id' => $this->buyer->id, 'status' => 'used', 'used_at' => now(),
            'source' => 'loyalty', 'expires_at' => now()->subDay()]);
        app(LoyaltyLedger::class)->debit($this->buyer->id, LoyaltyTransaction::REDEEM_COUPON, 300, customerCouponId: $coupon->id, onceKey: 'redeem_coupon:'.$coupon->id);
        CouponRedemption::create(['customer_coupon_id' => $coupon->id, 'campaign_id' => $campaign->id, 'order_id' => $order->id,
            'user_id' => $this->buyer->id, 'funder' => 'platform', 'discount_amount' => 3000, 'shipping_discount' => 0, 'status' => 'applied']);
        $this->assertSame(0, $this->balance($this->buyer));

        app(CouponRedeemer::class)->reverse($order);

        $this->assertSame('expired', $coupon->fresh()->status);
        $this->assertSame(300, $this->balance($this->buyer));
    }

    // ───── 13 + EXTRA A) التحليلات ─────

    public function test_a_cancelled_parcel_is_not_counted_as_sales_on_the_seller_dashboard_and_analytics(): void
    {
        [$order, $vendors, $parcels] = $this->multiOrder([10000, 8000]);
        $this->cancelParcel($parcels[0]);
        $order->fresh()->changeStatus('processing');

        $analytics = app(SellerAnalyticsService::class);
        $this->assertEquals(0, $analytics->summary($vendors[0])['totals']['sales']);
        $this->assertEquals(80, $analytics->summary($vendors[1])['totals']['sales']);

        $this->actingAs($vendors[0]->user, 'sanctum')->getJson('/api/v1/seller/dashboard')->assertOk()
            ->assertJsonPath('total_sales', 0)->assertJsonPath('top_products.0.sold_count', 0);
        $this->actingAs($vendors[1]->user, 'sanctum')->getJson('/api/v1/seller/dashboard')->assertOk()
            ->assertJsonPath('total_sales', 80)->assertJsonPath('top_products.0.sold_count', 1);
    }

    public function test_admin_showcase_revenue_is_read_from_the_ledger(): void
    {
        $seller = $this->vendor()->user;
        app(LedgerService::class)->showcaseFee($seller->id, 50.0, 'حجز', 1);
        app(LedgerService::class)->showcaseRefund($seller->id, 20.0, 'استرجاع', 1);

        $this->assertEqualsWithDelta(30.0, app(AdminAnalyticsService::class)->summary(30)['finance']['showcase_revenue'], 0.001);
    }

    // ───── 14) رقم كشف الحساب ─────

    public function test_two_statements_starting_on_different_days_of_one_month_get_different_numbers(): void
    {
        Storage::fake('local');
        $seller = $this->vendor()->user;
        $statements = app(StatementService::class);

        $first = $statements->generate($seller, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-10'), $this->admin->id);
        $second = $statements->generate($seller, Carbon::parse('2026-11-15'), Carbon::parse('2026-11-30'), $this->admin->id);

        $this->assertNotSame($first->number, $second->number);
        $this->assertStringEndsWith('-002', $second->number);
        $this->assertSame(2, SellerStatement::where('seller_id', $seller->id)->count());
    }

    // ───── 18) الحوالة ─────

    public function test_a_late_processing_answer_does_not_overwrite_a_paid_payout(): void
    {
        $vendor = $this->vendor();
        $withdrawal = WithdrawalRequest::create(['vendor_id' => $vendor->id, 'amount' => 5000, 'status' => 'paid', 'transfer_reference' => 'TR-1', 'paid_at' => now()]);

        app(PayoutService::class)->applyResult($withdrawal, new PayoutResult('processing', 'TR-2'));

        $this->assertSame('paid', $withdrawal->fresh()->status);
        $this->assertSame('TR-1', $withdrawal->fresh()->transfer_reference);
    }
}
