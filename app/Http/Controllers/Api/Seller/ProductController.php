<?php

namespace App\Http\Controllers\Api\Seller;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Services\ImageUploadService;
use App\Services\PhotoStudio\PhotoStudio;
use App\Services\ProductVariantSync;
use App\Support\ProductOptions;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ProductController extends Controller
{
    public function __construct(private readonly ImageUploadService $imageUploadService) {}

    public function index(Request $request)
    {
        $products = $request->user()->sellerProfile
            ->products()
            ->with('primaryImage', 'category')
            ->latest()
            ->paginate(20);

        return ProductResource::collection($products);
    }

    public function store(Request $request)
    {
        $vendor = $request->user()->sellerProfile;
        abort_unless($vendor?->isApproved(), 403, 'يجب اعتماد متجرك من الإدارة أولاً.');

        $validated = $this->validateProduct($request);

        $product = $vendor->products()->create([
            ...$validated,
            'weight_grams' => Product::gramsFromKg($validated['weight_kg'] ?? null),
            'slug' => Str::slug($validated['name']).'-'.Str::random(6),
            'price' => (int) round($validated['price'] * 100),
            'compare_at_price' => ! empty($validated['compare_at_price']) ? (int) round($validated['compare_at_price'] * 100) : null,
        ]);

        if ($product->stock_quantity > 0) {
            $product->inventoryMovements()->create([
                'quantity_change' => $product->stock_quantity,
                'reason' => 'restock',
                'quantity_after' => $product->stock_quantity,
                'note' => 'رصيد افتتاحي عند إنشاء المنتج',
            ]);
        }

        $this->storeImages($request, $product);
        app(PhotoStudio::class)->enhanceNewImages($request->boolean('enhance_images'), $product, 0);
        app(ProductVariantSync::class)->sync($request, $product, false);

        return new ProductResource($product->load('images', 'category', 'variants'));
    }

    public function update(Request $request, Product $product)
    {
        Gate::authorize('manage', $product);

        $validated = $this->validateProduct($request, $product->id);
        $contentChanged = $product->contentDiffers($validated);
        $isBeingReactivated = $product->status !== 'active' && $validated['status'] === 'active';

        $product->update([
            ...Arr::except($validated, ['stock_quantity']),
            'weight_grams' => array_key_exists('weight_kg', $validated) ? Product::gramsFromKg($validated['weight_kg']) : $product->weight_grams,
            'price' => (int) round($validated['price'] * 100),
            'compare_at_price' => ! empty($validated['compare_at_price']) ? (int) round($validated['compare_at_price'] * 100) : null,
        ]);

        if ($isBeingReactivated) {
            $product->update(['admin_approved_at' => null, 'rejection_note' => null]);
        }

        // الكمية: ما غيّره البائع فقط، فلا يرجّع الحفظ كمية بيعت أثناء فتح الشاشة
        app(ProductVariantSync::class)->applyStockEdit(
            $product, (int) $validated['stock_quantity'], ProductVariantSync::snapshot($request)['product'], 'تعديل يدوي عبر التطبيق',
        );

        $lastImageId = (int) $product->images()->max('id');
        $newImages = $this->storeImages($request, $product);
        app(PhotoStudio::class)->enhanceNewImages($request->boolean('enhance_images'), $product, $lastImageId);
        app(ProductVariantSync::class)->sync($request, $product, $request->boolean('replace_variants') || $request->has('variant_size') || $request->has('variant_color'));
        $backToReview = $product->returnToReviewIf($contentChanged || $newImages > 0);

        return (new ProductResource($product->load('images', 'category', 'variants')))
            ->additional(['message' => $backToReview ? __(Product::BACK_TO_REVIEW_MESSAGE) : null]);
    }

    public function destroy(Request $request, Product $product)
    {
        Gate::authorize('manage', $product);
        $product->delete();

        return response()->json(['message' => 'تم حذف المنتج.']);
    }

    /**
     * إدخال كمية سريع: إضافة/تعديل رصيد المخزون دون فتح نموذج تعديل المنتج كامل.
     * {change} موجب = إضافة، سالب = خصم. {set} تعيين رصيد مطلق.
     */
    public function quickStock(Request $request, Product $product)
    {
        Gate::authorize('manage', $product);

        // مخزون منتج له ألوان/مقاسات = مجموعها؛ تعديله مباشرة يفصله عن الكميات الحقيقية
        if ($product->variants()->where('is_active', true)->exists()) {
            return response()->json(['message' => 'لهذا المنتج ألوان ومقاسات: عدّل كمية كل لون/مقاس من شاشة تعديل المنتج.'], 422);
        }

        $validated = $request->validate([
            'change' => ['required_without:set', 'integer', 'min:-100000'],
            'set' => ['required_without:change', 'integer', 'min:0'],
        ]);

        // تحت قفل المنتج، كالشراء: بيع في نفس اللحظة لا يضيع من الحساب
        $change = DB::transaction(function () use ($product, $validated): int {
            $locked = Product::whereKey($product->id)->lockForUpdate()->first();
            $change = isset($validated['set'])
                ? max(0, (int) $validated['set']) - (int) $locked->stock_quantity
                : (int) $validated['change'];
            if ($change !== 0) {
                $locked->adjustStock($change, $change > 0 ? 'restock' : 'adjustment',
                    $change > 0 ? 'إدخال كمية سريع من التطبيق' : 'خصم كمية سريع من التطبيق');
            }

            return $change;
        });
        $product->refresh();

        if ($change === 0) {
            return response()->json([
                'stock_quantity' => $product->stock_quantity,
                'is_low_stock' => $product->isLowStock(),
                'message' => 'لا تغيير.',
            ]);
        }

        return response()->json([
            'stock_quantity' => $product->stock_quantity,
            'is_low_stock' => $product->isLowStock(),
            'message' => $change > 0 ? 'تمت إضافة المخزون.' : 'تم خصم الكمية.',
        ]);
    }

    public function destroyImage(Request $request, Product $product, int $imageId)
    {
        Gate::authorize('manage', $product);

        $image = $product->images()->findOrFail($imageId);
        $wasPrimary = $image->is_primary;

        Storage::disk('public')->delete($image->path);
        $image->delete();

        if ($wasPrimary) {
            $product->images()->orderBy('sort_order')->first()?->update(['is_primary' => true]);
        }

        return response()->json(['message' => 'تم حذف الصورة.']);
    }

    public function setPrimaryImage(Request $request, Product $product, int $imageId)
    {
        Gate::authorize('manage', $product);

        $image = $product->images()->findOrFail($imageId);
        $product->images()->update(['is_primary' => false]);
        $image->update(['is_primary' => true]);

        return response()->json(['message' => 'تم تعيينها كصورة رئيسية.']);
    }

    /**
     * قائمة المنتجات التي وصلت حد المخزون المنخفض (لتنبيه البائع).
     */
    public function lowStock(Request $request)
    {
        $vendor = $request->user()->sellerProfile;
        abort_unless($vendor, 404);

        $products = $vendor->products()
            ->where('status', 'active')
            ->whereColumn('stock_quantity', '<=', 'low_stock_threshold')
            ->orderBy('stock_quantity')
            ->with('primaryImage')
            ->get(['id', 'name', 'slug', 'stock_quantity', 'low_stock_threshold'])
            ->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'slug' => $p->slug,
                'stock_quantity' => $p->stock_quantity,
                'low_stock_threshold' => $p->low_stock_threshold,
                'image' => $p->primaryImage ? asset('storage/'.$p->primaryImage->path) : null,
            ]);

        return response()->json(['data' => $products]);
    }

    private function validateProduct(Request $request, ?int $ignoreProductId = null): array
    {
        return $request->validate([
            'category_id' => ['required', 'exists:categories,id,deleted_at,NULL'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'sku' => ['required', 'string', 'max:100', 'unique:products,sku'.($ignoreProductId ? ",{$ignoreProductId}" : '')],
            ...Product::priceRules($request),
            'stock_quantity' => ['required', 'integer', 'min:0'],
            'low_stock_threshold' => ['nullable', 'integer', 'min:0'],
            'weight_kg' => ['nullable', 'numeric', 'min:0', 'max:1000'], // للشحن: طرد 10 كغ فأكثر أجرته أعلى
            'status' => ['required', 'in:draft,active,inactive'],
            'images.*' => ImageUploadService::validationRules(required: false),
            'image_color' => ['nullable', 'array'],
            'image_color.*' => ['nullable', 'string', 'max:50'],
            'image_color_name' => ['nullable', 'array'],
            'image_color_name.*' => ['nullable', 'string', 'max:50'],
            'existing_image_color' => ['nullable', 'array'],
            'existing_image_color.*' => ['nullable', 'string', 'max:50'],
            'existing_image_color_name' => ['nullable', 'array'],
            'existing_image_color_name.*' => ['nullable', 'string', 'max:50'],
            'replace_variants' => ['nullable', 'boolean'],
            'variant_color' => ['nullable', 'array'],
            'variant_color.*' => ['nullable', 'string', 'max:50'],
            'variant_color_name' => ['nullable', 'array'],
            'variant_color_name.*' => ['nullable', 'string', 'max:50'],
            'variant_size' => ['nullable', 'array'],
            'variant_size.*' => ['nullable', 'string', 'max:50'],
            'variant_sku' => ['nullable', 'array'],
            'variant_sku.*' => ['nullable', 'string', 'max:100'],
            'variant_original_color' => ['nullable', 'array'],
            'variant_original_color.*' => ['nullable', 'string', 'max:50'],
            'variant_price_adjustment' => ['nullable', 'array'],
            'variant_price_adjustment.*' => ['nullable', 'numeric', 'min:0'],
            'variant_stock_quantity' => ['nullable', 'array'],
            'variant_stock_quantity.*' => ['nullable', 'integer', 'min:0'],
        ], [...ImageUploadService::validationMessages('images.*'), ...Product::priceMessages()]);
    }

    private function canonicalImageColor(string $color): string
    {
        $color = trim($color);

        return ProductOptions::isHex($color) ? ProductOptions::canonicalHex($color) : $color;
    }

    /** يحفظ صور النموذج ويُرجع عدد الصور الجديدة. */
    private function storeImages(Request $request, Product $product): int
    {
        $colors = (array) $request->input('image_color', []);
        $colorNames = (array) $request->input('image_color_name', []);
        foreach ((array) $request->input('existing_image_color', []) as $imgId => $c) {
            $name = $request->input("existing_image_color_name.$imgId");
            $img = $product->images()->whereKey($imgId)->first();
            $c = $this->canonicalImageColor((string) $c);
            if ($img) {
                $img->update(['color' => $c ?: null, 'color_name' => trim((string) $name) ?: ($c ?: null)]);
            }
        }
        if (! $request->hasFile('images')) {
            return 0;
        }

        $hasPrimary = $product->images()->where('is_primary', true)->exists();
        $nextOrder = (int) $product->images()->max('sort_order');
        $savedCount = 0;

        foreach ($request->file('images') as $idx => $file) {
            $path = $this->imageUploadService->store($file, 'products');
            if ($path === null) {
                continue;
            }
            $color = $this->canonicalImageColor((string) ($colors[$idx] ?? '')) ?: null;
            $colorName = trim((string) ($colorNames[$idx] ?? '')) ?: $color;
            $product->images()->create([
                'path' => $path,
                'is_primary' => ! $hasPrimary && $savedCount === 0,
                'sort_order' => $nextOrder + $savedCount + 1,
                'color' => $color,
                'color_name' => $colorName,
            ]);
            $savedCount++;
        }

        return $savedCount;
    }
}
