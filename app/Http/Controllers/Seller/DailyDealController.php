<?php

namespace App\Http\Controllers\Seller;

use App\Http\Controllers\Controller;
use App\Models\DailyDeal;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class DailyDealController extends Controller
{
    /**
     * منتجات البائع المؤهلة لدخول عروض اليوم (مفعلة ومعتمدة من الإدارة).
     */
    private function eligibleProducts()
    {
        return Product::whereHas('vendor', function ($q) {
            $q->where('user_id', auth()->id());
        })
            ->where('status', 'active')
            ->whereNotNull('admin_approved_at')
            ->orderBy('name')
            ->get(['id', 'name', 'price']);
    }

    public function index()
    {
        $deals = DailyDeal::whereHas('product.vendor', function ($q) {
            $q->where('user_id', auth()->id());
        })
            ->with('product')
            ->latest()
            ->paginate(15);

        return view('seller.daily-deals.index', compact('deals'));
    }

    /** مثل التطبيق: المتجر غير المعتمد (أو الموقوف) لا ينشئ عروضاً ولا يعدّلها. */
    private function ensureApprovedStore(): void
    {
        abort_unless(auth()->user()->sellerProfile?->isApproved(), 403, 'يجب اعتماد متجرك من الإدارة أولاً.');
    }

    public function create()
    {
        $this->ensureApprovedStore();
        $products = $this->eligibleProducts();
        abort_if($products->isEmpty(), 404, 'لا توجد منتجات مؤهلة. يجب أن يكون منتجك مفعلاً ومعتمداً من الإدارة.');

        return view('seller.daily-deals.create', compact('products'));
    }

    public function store(Request $request)
    {
        $this->ensureApprovedStore();
        $validated = $request->validate(DailyDeal::rules($request), DailyDeal::ruleMessages());
        $validated['special_price'] = $request->filled('special_price') ? $validated['special_price'] : null;

        // تأكيد أن المنتج يملكه البائع فعلاً
        Product::whereHas('vendor', function ($q) {
            $q->where('user_id', auth()->id());
        })
            ->where('status', 'active')
            ->whereNotNull('admin_approved_at')
            ->findOrFail($validated['product_id']);

        // منع تداخل عرضين على نفس المنتج
        DailyDeal::ensureNoOverlap((int) $validated['product_id'], $validated['starts_at'], $validated['ends_at']);

        $validated['is_active'] = true;
        DailyDeal::create($validated);

        return redirect()->route('seller.daily-deals.index')
            ->with('success', 'تم إضافة العرض اليومي بنجاح وسيظهر تلقائياً في وقت بدايته.');
    }

    public function edit(DailyDeal $deal)
    {
        Gate::authorize('manage', $deal);
        $this->ensureApprovedStore();
        $products = $this->eligibleProducts();

        return view('seller.daily-deals.edit', ['deal' => $deal, 'products' => $products]);
    }

    public function update(Request $request, DailyDeal $deal)
    {
        Gate::authorize('manage', $deal);
        $this->ensureApprovedStore();

        $validated = $request->validate(DailyDeal::rules($request) + [
            'is_active' => ['sometimes', 'boolean'],
        ], DailyDeal::ruleMessages());
        $validated['special_price'] = $request->filled('special_price') ? $validated['special_price'] : null;

        Product::whereHas('vendor', function ($q) {
            $q->where('user_id', auth()->id());
        })
            ->where('status', 'active')
            ->whereNotNull('admin_approved_at')
            ->findOrFail($validated['product_id']);

        DailyDeal::ensureNoOverlap((int) $validated['product_id'], $validated['starts_at'], $validated['ends_at'], $deal->id);

        $deal->update($validated);

        return redirect()->route('seller.daily-deals.index')
            ->with('success', 'تم تحديث العرض اليومي بنجاح.');
    }

    public function destroy(DailyDeal $deal)
    {
        Gate::authorize('manage', $deal);
        $deal->delete();

        return redirect()->route('seller.daily-deals.index')
            ->with('success', 'تم حذف العرض اليومي.');
    }

    public function toggleStatus(DailyDeal $deal)
    {
        Gate::authorize('manage', $deal);
        $this->ensureApprovedStore();
        $deal->update(['is_active' => ! $deal->is_active]);

        return redirect()->route('seller.daily-deals.index')
            ->with('success', 'تم تحديث حالة العرض.');
    }
}
