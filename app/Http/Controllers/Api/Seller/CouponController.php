<?php

namespace App\Http\Controllers\Api\Seller;

use App\Coupons\CouponPresenter;
use App\Coupons\Models\CouponCampaign;
use App\Coupons\SellerCampaignWriter;
use App\Coupons\SellerCouponStats;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** كوبونات البائع في التطبيق: نفس قواعد لوحة البائع في الموقع (SellerCampaignWriter). */
class CouponController extends Controller
{
    public function __construct(private readonly SellerCampaignWriter $writer) {}

    public function index(Request $request): JsonResponse
    {
        $seller = $request->user()->sellerProfile;
        $page = CouponCampaign::ofSeller($seller->id)->with(['seller', 'targets'])->latest()->paginate(20);

        return response()->json([
            'data' => $page->getCollection()->map(fn (CouponCampaign $c) => $this->present($c))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'block_reason' => SellerCampaignWriter::blockReason($seller),
            'review_above_percent' => CouponCampaign::REVIEW_ABOVE_PERCENT,
            'max_percent' => SellerCampaignWriter::MAX_PERCENT,
            'followers_count' => $seller->followers()->count(),
            'products' => Product::where('vendor_id', $seller->id)->orderBy('name')->withCount('variants')
                ->get(['id', 'name', 'price'])
                ->map(fn (Product $p) => ['id' => $p->id, 'name' => $p->name, 'price' => $p->price / 100, 'has_variants' => $p->variants_count > 0])
                ->values(),
        ]);
    }

    public function show(Request $request, CouponCampaign $campaign, SellerCouponStats $stats): JsonResponse
    {
        abort_unless(Gate::allows('manage', $campaign), 404);
        $campaign->load(['seller', 'targets']);
        $numbers = $stats->for($campaign);

        return response()->json([
            'data' => $this->present($campaign),
            'stats' => [
                'issued' => $numbers['issued'],
                'redeemed' => $numbers['redeemed'],
                'discount_total' => $numbers['discount_total'] / 100,
                'sales_total' => $numbers['sales_total'] / 100,
            ],
            // آخر الطلبات التي استُخدم فيها (نفس صفحة الكوبون في الموقع)
            'recent_orders' => $stats->recentOrders($campaign)->map(fn ($redemption) => [
                'order_number' => $redemption->order?->order_number,
                'status' => $redemption->order?->status,
                'status_label' => __(Order::STATUS_LABELS[$redemption->order?->status] ?? (string) $redemption->order?->status),
                'reversed' => $redemption->status === 'reversed',
                'saving' => ((int) $redemption->discount_amount + (int) $redemption->shipping_discount) / 100,
                'created_at' => $redemption->order?->created_at,
            ])->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $seller = $request->user()->sellerProfile;
        if ($reason = SellerCampaignWriter::blockReason($seller)) {
            return response()->json(['message' => $reason], 403);
        }

        $data = $request->validate(SellerCampaignWriter::rules($seller), SellerCampaignWriter::messages());
        $campaign = $this->writer->publish($data, $seller, $request->user());

        return response()->json([
            'message' => SellerCampaignWriter::createdMessage($campaign),
            'data' => $this->present($campaign->fresh(['seller', 'targets'])),
        ], 201);
    }

    public function update(Request $request, CouponCampaign $campaign): JsonResponse
    {
        abort_unless(Gate::allows('manage', $campaign), 404);
        if ($reason = SellerCampaignWriter::notEditableReason($campaign)) {
            return response()->json(['message' => $reason], 403);
        }

        $data = $request->validate(SellerCampaignWriter::updateRules($campaign, $request->user()->sellerProfile), SellerCampaignWriter::messages());
        $campaign = $this->writer->update($campaign, $data);

        return response()->json([
            'message' => __('حُفظت التعديلات.'),
            'data' => $this->present($campaign->fresh(['seller', 'targets'])),
        ]);
    }

    /** البائع يوقف ويشغّل كوبونه فقط؛ ما أوقفته الإدارة أو ينتظر مراجعتها ليس بيده. */
    public function toggle(CouponCampaign $campaign): JsonResponse
    {
        abort_unless(Gate::allows('manage', $campaign), 404);

        try {
            $this->writer->toggle($campaign);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => $campaign->status === 'paused' ? __('أوقفت الكوبون مؤقتاً.') : __('الكوبون يعمل من جديد.'),
            'data' => $this->present($campaign->fresh(['seller', 'targets'])),
        ]);
    }

    public function destroy(CouponCampaign $campaign): JsonResponse
    {
        abort_unless(Gate::allows('manage', $campaign), 404);

        try {
            $this->writer->delete($campaign);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => __('حُذف الكوبون.')]);
    }

    /** @return array<string, mixed> */
    private function present(CouponCampaign $c): array
    {
        return CouponPresenter::campaign($c) + [
            'status_label' => __($c->statusLabel()),
            'review_note' => $c->review_note,
            'is_locked' => $c->isLocked(),
            'is_editable' => SellerCampaignWriter::isEditable($c),
            'auto_followers' => (bool) $c->auto_followers,
            'buy_product_id' => $c->buy_product_id,
            'gift_product_id' => $c->gift_product_id,
            'product_ids' => $c->scope === 'products' ? $c->targetIds('product') : [],
        ];
    }
}
