<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\OrderItem;
use App\Services\StoreRatingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** تقييم المتجر من صفحة الطلب (نفس قواعد التطبيق: StoreRatingService). */
class StoreRatingController extends Controller
{
    public function store(Request $request, OrderItem $orderItem, StoreRatingService $ratings): RedirectResponse
    {
        Gate::authorize('review', $orderItem);
        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $ratings->rate($request->user(), $orderItem, (int) $validated['rating'], $validated['comment'] ?? null);
        } catch (\DomainException $e) {
            return back()->with('error', __($e->getMessage()));
        }

        return back()->with('success', __('شكراً لتقييمك المتجر.'));
    }
}
