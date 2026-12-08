<?php

namespace App\Coupons;

use App\Coupons\Models\CouponCampaign;
use App\Coupons\Models\CouponCampaignTarget;
use App\Coupons\Models\CustomerCoupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\SellerProfile;
use App\Models\User;
use App\Services\SellerInsights;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * كوبونات يرسلها البائع لزبائن محددين بكبسة وحدة، ويتحمّل خصمها مثل باقي كوبوناته:
 * - «المهتمين»: لمن حطّ المنتج بالمفضلة أو بالسلة وما اشتراه.
 * - «بطاقة الشكر»: لزبون الطلب، للطلب الجاي من نفس المتجر.
 * لا تظهر بصفحة المتجر (الجمهور «عميل معيّن»).
 */
class SellerTargetedCoupons
{
    public const INTERESTED = 'interested';

    public const THANK_YOU = 'thank_you';

    public const MIN_PERCENT = 5;

    public const MAX_PERCENT = CouponCampaign::REVIEW_ABOVE_PERCENT;

    /** لا يُرسل خصم «المهتمين» لنفس المنتج أكثر من مرة خلال هذه المدة. */
    public const INTERESTED_COOLDOWN_DAYS = 7;

    public const THANK_YOU_PERCENTS = [5, 10, 15, 20];

    /** مدة صلاحية كوبون بطاقة الشكر في محفظة الزبون. */
    public const THANK_YOU_VALID_DAYS = 30;

    public function __construct(private readonly CouponIssuer $issuer, private readonly SellerInsights $insights) {}

    public static function interestedRules(): array
    {
        return [
            'percent' => ['required', 'integer', 'min:'.self::MIN_PERCENT, 'max:'.self::MAX_PERCENT],
            'days' => ['required', 'integer', 'min:1', 'max:14'],
        ];
    }

    public static function interestedMessages(): array
    {
        return [
            'percent.required' => __('اختر نسبة الخصم.'),
            'percent.min' => __('أقل خصم :n%.', ['n' => self::MIN_PERCENT]),
            'percent.max' => __('أعلى خصم :n%.', ['n' => self::MAX_PERCENT]),
            'days.required' => __('اختر مدة الخصم.'),
            'days.max' => __('أطول مدة 14 يوم.'),
        ];
    }

    /** متى أُرسل آخر خصم «مهتمين» لهذا المنتج، إن كان خلال مدة الانتظار. */
    public function interestedSentAt(Product $product): ?Carbon
    {
        return CouponCampaign::query()
            ->where('seller_profile_id', $product->vendor_id)
            ->where('trigger', self::INTERESTED)
            ->where('created_at', '>=', now()->subDays(self::INTERESTED_COOLDOWN_DAYS))
            ->whereHas('targets', fn ($q) => $q->where('target_type', 'product')->where('target_id', $product->id))
            ->latest()->value('created_at');
    }

    /**
     * يرسل خصماً على المنتج لكل المهتمين به. يُعيد عدد من وصلهم.
     *
     * @throws \DomainException برسالة للبائع
     */
    public function sendToInterested(SellerProfile $seller, Product $product, int $percent, int $days, User $by): int
    {
        if ($reason = SellerCampaignWriter::blockReason($seller)) {
            throw new \DomainException($reason);
        }
        if ($this->interestedSentAt($product)) {
            throw new \DomainException(__('بعتت خصم للمهتمين بهالمنتج من وقت قريب. فيك تبعت مرة تانية بعد :n أيام.', ['n' => self::INTERESTED_COOLDOWN_DAYS]));
        }

        $users = User::whereIn('id', $this->insights->interestedUserIds($product))->get();
        if ($users->isEmpty()) {
            throw new \DomainException(__('ما في حدا مهتم بهالمنتج حالياً.'));
        }

        $campaign = DB::transaction(function () use ($seller, $product, $percent, $days, $by, $users) {
            $campaign = CouponCampaign::create($this->base($seller, $by) + [
                'title' => mb_substr(__('خصم خاص على :name', ['name' => $product->name]), 0, 120),
                'value' => $percent,
                'scope' => 'products',
                'trigger' => self::INTERESTED,
                'ends_at' => now()->addDays($days)->endOfDay(),
                'total_limit' => $users->count(),
            ]);
            CouponCampaignTarget::create(['campaign_id' => $campaign->id, 'target_type' => 'product', 'target_id' => $product->id]);

            return $campaign;
        });

        return $users->filter(fn (User $user) => $this->issuer->issue($campaign, $user, self::INTERESTED) !== null)->count();
    }

    /** يضع كوبون شكر بمحفظة زبون الطلب. يُعيد النسخة، أو null إن كان عنده نسخة متاحة أصلاً. */
    public function thankYou(SellerProfile $seller, Order $order, int $percent, User $by): ?CustomerCoupon
    {
        if ($reason = SellerCampaignWriter::blockReason($seller)) {
            throw new \DomainException($reason);
        }
        $customer = $order->user;
        if (! $customer || $customer->role !== 'customer') {
            return null;
        }

        $campaign = CouponCampaign::running()->ofSeller($seller->id)
            ->where('trigger', self::THANK_YOU)->where('value', $percent)->first()
            ?? CouponCampaign::create($this->base($seller, $by) + [
                'title' => __('شكراً لأنك اشتريت من :store', ['store' => $seller->store_name]),
                'value' => $percent,
                'scope' => 'all',
                'trigger' => self::THANK_YOU,
                'ends_at' => now()->addYear()->endOfDay(),
                'valid_days' => self::THANK_YOU_VALID_DAYS,
                'per_customer_limit' => 5,
                'total_limit' => 100000,
            ]);

        return $this->issuer->issue($campaign, $customer, self::THANK_YOU);
    }

    /** كوبون الشكر المتاح لزبون الطلب من هذا المتجر (يظهر على البطاقة). */
    public function thankYouCouponFor(SellerProfile $seller, Order $order): ?CustomerCoupon
    {
        return CustomerCoupon::where('user_id', $order->user_id)->where('status', 'available')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->whereHas('campaign', fn ($q) => $q->where('seller_profile_id', $seller->id)->where('trigger', self::THANK_YOU))
            ->with('campaign')->latest()->first();
    }

    private function base(SellerProfile $seller, User $by): array
    {
        return [
            'funder' => 'seller',
            'seller_profile_id' => $seller->id,
            'type' => 'percentage',
            'max_discount' => null,
            'min_order_amount' => 0,
            'audience' => 'specific',
            'starts_at' => now(),
            'per_customer_limit' => 1,
            'status' => 'active',
            'created_by' => $by->id,
        ];
    }
}
