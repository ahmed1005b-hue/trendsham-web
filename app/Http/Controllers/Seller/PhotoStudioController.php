<?php

namespace App\Http\Controllers\Seller;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\PhotoStudio\PhotoStudio;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** استوديو الصور: البائع يشيل خلفية صورة منتجه ويختار خلفية بيضاء أو مشهداً. */
class PhotoStudioController extends Controller
{
    public function show(Product $product, ProductImage $image, PhotoStudio $studio): View|RedirectResponse
    {
        $this->authorizeImage($product, $image);
        abort_unless($studio->enabled(), 404);

        try {
            $scenes = $studio->previews($image);
        } catch (DomainException $e) {
            return redirect()->route('seller.products.edit', $product)->with('error', $e->getMessage());
        }

        return view('seller.products.studio', compact('product', 'image', 'scenes'));
    }

    public function update(Request $request, Product $product, ProductImage $image, PhotoStudio $studio): RedirectResponse
    {
        $this->authorizeImage($product, $image);
        abort_unless($studio->enabled(), 404);
        $validated = $request->validate(['scene' => ['required', Rule::in(PhotoStudio::sceneKeys())]]);

        try {
            $studio->apply($image, $validated['scene']);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('seller.products.edit', $product)->with('success', __('تم تحسين الصورة.'));
    }

    public function destroy(Product $product, ProductImage $image, PhotoStudio $studio): RedirectResponse
    {
        $this->authorizeImage($product, $image);

        try {
            $studio->restore($image);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('seller.products.edit', $product)->with('success', __('رجعت الصورة الأصلية.'));
    }

    private function authorizeImage(Product $product, ProductImage $image): void
    {
        Gate::authorize('manage', $product);
        abort_unless($image->product_id === $product->id, 404);
    }
}
