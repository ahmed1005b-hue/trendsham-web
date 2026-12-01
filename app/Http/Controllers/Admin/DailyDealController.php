<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DailyDeal;
use App\Models\Product;
use Illuminate\Http\Request;

class DailyDealController extends Controller
{
    public function index()
    {
        $deals = DailyDeal::with('product')->latest()->paginate(15);

        return view('admin.daily-deals.index', compact('deals'));
    }

    public function create()
    {
        $products = Product::where('status', 'active')->where('admin_approved_at', '!=', null)->get();

        return view('admin.daily-deals.create', compact('products'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate(DailyDeal::rules($request), DailyDeal::ruleMessages());
        $validated['special_price'] = $request->filled('special_price') ? $validated['special_price'] : null;
        DailyDeal::ensureNoOverlap((int) $validated['product_id'], $validated['starts_at'], $validated['ends_at']);

        DailyDeal::create($validated);

        return redirect()->route('admin.daily-deals.index')
            ->with('success', 'تم إضافة منتج اليوم بنجاح.');
    }

    public function edit(DailyDeal $deal)
    {
        $products = Product::where('status', 'active')->where('admin_approved_at', '!=', null)->get();

        return view('admin.daily-deals.edit', compact('deal', 'products'));
    }

    public function update(Request $request, DailyDeal $deal)
    {
        $validated = $request->validate(DailyDeal::rules($request) + [
            'is_active' => ['sometimes', 'boolean'],
        ], DailyDeal::ruleMessages());
        $validated['special_price'] = $request->filled('special_price') ? $validated['special_price'] : null;
        DailyDeal::ensureNoOverlap((int) $validated['product_id'], $validated['starts_at'], $validated['ends_at'], $deal->id);

        $deal->update($validated);

        return redirect()->route('admin.daily-deals.index')
            ->with('success', 'تم تحديث منتج اليوم بنجاح.');
    }

    public function destroy(DailyDeal $deal)
    {
        $deal->delete();

        return redirect()->route('admin.daily-deals.index')
            ->with('success', 'تم حذف منتج اليوم.');
    }

    public function toggleStatus(DailyDeal $deal)
    {
        $deal->update(['is_active' => ! $deal->is_active]);

        return redirect()->route('admin.daily-deals.index')
            ->with('success', 'تم تحديث حالة المنتج.');
    }
}
