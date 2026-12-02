<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Payments\ShamCash;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** الزبون يكتب رقم عملية تحويل شام كاش لطلبه، ليطابقه المدير ويؤكد الدفع. */
class ShamCashController extends Controller
{
    public function store(Request $request, Order $order, ShamCash $shamCash): RedirectResponse
    {
        abort_unless($order->user_id === $request->user()->id, 404);
        $validated = $request->validate(ShamCash::referenceRules(), ShamCash::referenceMessages());

        try {
            $shamCash->submitReference($request->user(), $order, $validated['reference']);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('وصلنا رقم العملية. سنتأكد من التحويل ونبدأ تجهيز طلبك.'));
    }
}
