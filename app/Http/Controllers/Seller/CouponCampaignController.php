<?php

namespace App\Http\Controllers\Seller;

use App\Coupons\Models\CouponCampaign;
use App\Coupons\SellerCampaignWriter;
use App\Coupons\SellerCouponStats;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\SellerProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** كوبونات البائع: ينشئها لمتجره ويتحمّل خصمها من أرباحه. */
class CouponCampaignController extends Controller
{
    public function __construct(private readonly SellerCampaignWriter $writer) {}

    private function store_(Request $r): SellerProfile
    {
        return $r->user()->sellerProfile;
    }

    public function index(Request $r)
    {
        $seller = $this->store_($r);

        return view('seller.coupons.index', [
            'campaigns' => CouponCampaign::ofSeller($seller->id)->with('giftProduct')->latest()->paginate(20),
            'blockReason' => SellerCampaignWriter::blockReason($seller),
        ]);
    }

    public function create(Request $r)
    {
        $seller = $this->store_($r);

        return view('seller.coupons.create', $this->formData($seller) + [
            'campaign' => new CouponCampaign(['type' => 'percentage', 'scope' => 'all', 'audience' => 'collectable', 'per_customer_limit' => 1]),
            'blockReason' => SellerCampaignWriter::blockReason($seller),
        ]);
    }

    public function store(Request $r)
    {
        $seller = $this->store_($r);
        abort_if(SellerCampaignWriter::blockReason($seller), 403);

        $data = $r->validate(SellerCampaignWriter::rules($seller), SellerCampaignWriter::messages());
        $campaign = $this->writer->publish($data, $seller, $r->user());

        return redirect()->route('seller.coupons.index')->with('success', SellerCampaignWriter::createdMessage($campaign));
    }

    public function show(Request $r, CouponCampaign $campaign)
    {
        abort_unless(Gate::allows('manage', $campaign), 404);
        $campaign->load('giftProduct', 'buyProduct');

        return view('seller.coupons.show', [
            'campaign' => $campaign,
            'stats' => app(SellerCouponStats::class)->for($campaign),
            'recent' => app(SellerCouponStats::class)->recentOrders($campaign),
        ]);
    }

    public function edit(Request $r, CouponCampaign $campaign)
    {
        abort_unless(Gate::allows('manage', $campaign), 404);
        $campaign->load('targets');
        abort_unless(SellerCampaignWriter::isEditable($campaign), 403);

        return view('seller.coupons.create', $this->formData($this->store_($r)) + ['campaign' => $campaign, 'blockReason' => null]);
    }

    public function update(Request $r, CouponCampaign $campaign)
    {
        abort_unless(Gate::allows('manage', $campaign), 404);
        abort_unless(SellerCampaignWriter::isEditable($campaign), 403, (string) SellerCampaignWriter::notEditableReason($campaign));

        $data = $r->validate(SellerCampaignWriter::updateRules($campaign, $this->store_($r)), SellerCampaignWriter::messages());
        $this->writer->update($campaign, $data);

        return redirect()->route('seller.coupons.show', $campaign)->with('success', __('حُفظت التعديلات.'));
    }

    /** البائع يوقف ويشغّل كوبونه فقط؛ ما أوقفته الإدارة أو ينتظر مراجعتها ليس بيده. */
    public function toggle(Request $r, CouponCampaign $campaign)
    {
        abort_unless(Gate::allows('manage', $campaign), 404);

        try {
            $this->writer->toggle($campaign);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $campaign->status === 'paused' ? __('أوقفت الكوبون مؤقتاً.') : __('الكوبون يعمل من جديد.'));
    }

    public function destroy(Request $r, CouponCampaign $campaign)
    {
        abort_unless(Gate::allows('manage', $campaign), 404);

        try {
            $this->writer->delete($campaign);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('seller.coupons.index')->with('success', __('حُذف الكوبون.'));
    }

    private function formData(SellerProfile $seller): array
    {
        return [
            'products' => Product::where('vendor_id', $seller->id)->orderBy('name')
                ->withCount('variants')->get(['id', 'name', 'price', 'stock_quantity']),
            'followersCount' => $seller->followers()->count(),
            'commissionRate' => (float) $seller->effective_commission_rate,
        ];
    }
}
