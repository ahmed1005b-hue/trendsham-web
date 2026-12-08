<?php

namespace App\Models;

use App\Models\Concerns\FreesUniqueValuesWhenTrashed;
use App\Services\UsdPricing;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\Request;

class Product extends Model
{
    use FreesUniqueValuesWhenTrashed, SoftDeletes;

    /** أعمدة فريدة تتحرر عند الحذف المؤقت */
    public const UNIQUE_ON_TRASH = ['slug', 'sku'];

    protected $fillable = [
        'vendor_id',
        'category_id',
        'name',
        'slug',
        'description',
        'sku',
        'price',
        'compare_at_price',
        'usd_price',
        'usd_compare_at_price',
        'stock_quantity',
        'weight_grams',
        'low_stock_threshold',
        'status',
        'admin_approved_at',
        'rejection_note',
    ];

    public const BACK_TO_REVIEW_MESSAGE = 'تم تحديث المنتج. تغيّر الاسم أو الوصف أو القسم أو الصور، فهو بانتظار موافقة الإدارة من جديد قبل ظهوره للزوار.';

    /** أعلى «سعر قبل الخصم» = ضعف السعر الحالي (خصم 50% على الأكثر): لا خصومات وهمية. */
    public const MAX_LIST_PRICE_MULTIPLIER = 2;

    /** أعلى سعر للمنتج بالليرة (مليار ل.س). */
    public const MAX_PRICE = 1000000000;

    /**
     * قواعد السعر للبائع والموظف: سعر 1 ل.س على الأقل، و«السعر قبل الخصم» أعلى منه ولا يتجاوز ضعفه.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function priceRules(Request $request): array
    {
        // السعر بالدولار (price_currency=USD): أقل سعر 0.01 $، ويُحوَّل لليرة عند الحفظ (UsdPricing)
        $usd = UsdPricing::isUsd($request);

        return [
            ...UsdPricing::currencyRules(),
            'price' => ['required', 'numeric', 'min:'.($usd ? '0.01' : '1'), 'max:'.($usd ? UsdPricing::MAX_USD : self::MAX_PRICE)],
            'compare_at_price' => ['nullable', 'numeric', 'gt:price', function (string $attribute, mixed $value, Closure $fail) use ($request): void {
                $price = (float) $request->input('price');
                if ($price > 0 && (float) $value > $price * self::MAX_LIST_PRICE_MULTIPLIER) {
                    $fail(__('السعر قبل الخصم لا يزيد على ضعف السعر الحالي (خصم 50% على الأكثر).'));
                }
            }],
        ];
    }

    /** @return array<string, string> */
    public static function priceMessages(?Request $request = null): array
    {
        $usd = $request !== null && UsdPricing::isUsd($request);

        return [
            'price.min' => $usd ? __('أقل سعر للمنتج 0.01 دولار.') : __('أقل سعر للمنتج 1 ل.س.'),
            'price.max' => $usd ? __('أعلى سعر للمنتج مليون دولار.') : __('أعلى سعر للمنتج مليار ل.س.'),
            'compare_at_price.gt' => __('السعر قبل الخصم يجب أن يكون أعلى من السعر الحالي.'),
        ];
    }

    /** هل يغيّر هذا التعديل ما راجعته الإدارة: الاسم أو الوصف أو القسم. */
    public function contentDiffers(array $input): bool
    {
        $normalize = fn (mixed $text): string => trim(str_replace("\r\n", "\n", (string) $text));

        return $normalize($input['name'] ?? '') !== $normalize($this->name)
            || $normalize($input['description'] ?? '') !== $normalize($this->description)
            || (int) ($input['category_id'] ?? 0) !== (int) $this->category_id;
    }

    /**
     * منتج ظاهر غيّر البائع اسمه أو وصفه أو قسمه أو أضاف له صوراً: يعود لمراجعة الإدارة قبل أن يظهر من جديد.
     * السعر والكمية والألوان والمقاسات لا تحتاج مراجعة.
     */
    public function returnToReviewIf(bool $contentChanged): bool
    {
        if (! $contentChanged || $this->status !== 'active' || $this->admin_approved_at === null) {
            return false;
        }
        $this->update(['admin_approved_at' => null]);

        return true;
    }

    /** الوزن كما يكتبه البائع (كغ) إلى غرامات؛ الفارغ يبقى بلا وزن. */
    public static function gramsFromKg(mixed $kg): ?int
    {
        return $kg === null || $kg === '' ? null : (int) round((float) $kg * 1000);
    }

    protected function casts(): array
    {
        return ['admin_approved_at' => 'datetime'];
    }

    public function vendor()
    {
        return $this->belongsTo(SellerProfile::class, 'vendor_id');
    }

    public function seller()
    {
        return $this->vendor();
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * يدعم الربط بالـ id أو الـ slug معاً، لأن تطبيق الموبايل
     * يرسل أحياناً الـ id وأحياناً الـ slug حسب الشاشة.
     */
    /**
     * عند حذف المنتج: السلة والمفضلة تُمسحان كما كانتا، وعروض اليوم والأسئلة تُخفى معه.
     * عند استرجاعه: تعود أسئلته وقسمه إن كان القسم محذوفاً.
     */
    protected static function booted(): void
    {
        static::softDeleted(function (self $product): void {
            CartItem::where('product_id', $product->id)->delete();
            Favorite::where('product_id', $product->id)->delete();
            $product->dailyDeals()->delete();
            $product->questions()->delete();
        });

        static::restoring(function (self $product): void {
            $product->questions()->onlyTrashed()->where('deleted_at', '>=', $product->deleted_at)->restore();
            Category::onlyTrashed()->whereKey($product->category_id)->first()?->restore();
        });
    }

    public function resolveRouteBinding($value, $field = null)
    {
        $field = $field ?? (is_numeric($value) && ! str_contains((string) $value, '-') ? 'id' : 'slug');

        return $this->where($field, $value)->first();
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function images()
    {
        return $this->hasMany(ProductImage::class)->orderBy('sort_order');
    }

    public function primaryImage()
    {
        return $this->hasOne(ProductImage::class)->where('is_primary', true);
    }

    public function inventoryMovements()
    {
        return $this->hasMany(InventoryMovement::class);
    }

    public function orderItems()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function reviews()
    {
        return $this->hasMany(Review::class);
    }

    public function questions()
    {
        return $this->hasMany(ProductQuestion::class)->latest();
    }

    public function favorites()
    {
        return $this->hasMany(Favorite::class);
    }

    public function dailyDeals()
    {
        return $this->hasMany(DailyDeal::class);
    }

    public function variants()
    {
        return $this->hasMany(ProductVariant::class)->orderBy('color')->orderBy('size');
    }

    /**
     * العرض القائم الآن: شروط العرض داخل استعلام «الأحدث»، فلا يُخفي عرضٌ قادم أو موقوف عرضاً قائماً.
     * يربط العرض بمنتجه (chaperone) فلا يُحمَّل المنتج من جديد لحساب سعر العرض.
     */
    public function activeDailyDeal()
    {
        return $this->hasOne(DailyDeal::class)
            ->ofMany(['id' => 'max'], fn ($query) => $query->running(), 'activeDailyDeal')
            ->chaperone('product');
    }

    public function getEffectivePriceAttribute(): int
    {
        $deal = $this->relationLoaded('activeDailyDeal')
            ? $this->activeDailyDeal
            : $this->activeDailyDeal()->first();

        if ($deal) {
            return max(0, (int) round($deal->discounted_price));
        }

        return (int) $this->price;
    }

    public function getFormattedEffectivePriceAttribute(): string
    {
        return number_format($this->effective_price / 100).' ل.س';
    }

    public function getAverageRatingAttribute(): ?float
    {
        if (array_key_exists('reviews_avg_rating', $this->attributes)) {
            $average = $this->attributes['reviews_avg_rating'];

            return $average === null ? null : round((float) $average, 1);
        }

        $avg = $this->reviews()->avg('rating');

        return $avg ? round($avg, 1) : null;
    }

    public function getReviewsCountAttribute(): int
    {
        if (array_key_exists('reviews_count', $this->attributes)) {
            return (int) $this->attributes['reviews_count'];
        }

        return $this->reviews()->count();
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function scopePubliclyVisible($query)
    {
        // متجر معتمد فقط: لا يظهر منتج متجر موقوف أو مرفوض أو قيد المراجعة
        return $query->where('status', 'active')->whereNotNull('admin_approved_at')
            ->whereHas('vendor', fn ($v) => $v->where('status', 'approved'));
    }

    /** منتجات صفحة القسم: القسم الرئيسي يعرض منتجات أقسامه الفرعية أيضاً (الموقع والتطبيق). */
    public function scopeInCategory($query, Category $category)
    {
        return $query->whereIn('category_id', $category->productCategoryIds());
    }

    public function scopePendingReview($query)
    {
        return $query->where('status', 'active')->whereNull('admin_approved_at');
    }

    public function isLive(): bool
    {
        return $this->status === 'active' && $this->admin_approved_at !== null
            && $this->vendor?->status === 'approved';
    }

    public function isLowStock(): bool
    {
        return $this->stock_quantity <= $this->low_stock_threshold;
    }

    /** أيام بعد الإضافة يحمل فيها المنتج شارة «جديد» على بطاقته. */
    public const NEW_BADGE_DAYS = 7;

    /** منتج أُضيف حديثاً: بطاقته تحمل شارة «جديد» في الموقع والتطبيق. */
    public function isNew(): bool
    {
        return $this->created_at !== null && $this->created_at->gte(now()->subDays(self::NEW_BADGE_DAYS));
    }

    public function scopeApplySort($query, ?string $sort)
    {
        return match ($sort) {
            'price_asc' => $query->orderBy('price', 'asc'),
            'price_desc' => $query->orderBy('price', 'desc'),
            'rating' => $query->withAvg('reviews', 'rating')->orderByDesc('reviews_avg_rating'),
            default => $query->latest(),
        };
    }

    public function scopePriceBetween($query, $min, $max)
    {
        if ($min !== null && $min !== '') {
            $query->where('price', '>=', (int) round(((float) $min) * 100));
        }

        if ($max !== null && $max !== '') {
            $query->where('price', '<=', (int) round(((float) $max) * 100));
        }

        return $query;
    }

    public function getFormattedPriceAttribute(): string
    {
        return number_format($this->price / 100).' ل.س';
    }

    public function getFormattedCompareAtPriceAttribute(): ?string
    {
        return $this->compare_at_price ? number_format($this->compare_at_price / 100).' ل.س' : null;
    }

    public function getDiscountPercentageAttribute(): ?int
    {
        if (! $this->compare_at_price || $this->compare_at_price <= $this->price) {
            return null;
        }

        return (int) round((($this->compare_at_price - $this->price) / $this->compare_at_price) * 100);
    }

    public function adjustStock(int $change, string $reason, ?string $note = null): InventoryMovement
    {
        return \DB::transaction(function () use ($change, $reason, $note) {
            // يشمل المنتج المحذوف مؤقتاً: إرجاع طلب قديم يعيد مخزونه ليبقى صحيحاً عند استرجاعه
            $product = static::withTrashed()->whereKey($this->id)->lockForUpdate()->first();

            $newQuantity = max(0, $product->stock_quantity + $change);
            $product->update(['stock_quantity' => $newQuantity]);

            return $product->inventoryMovements()->create([
                'quantity_change' => $change,
                'reason' => $reason,
                'quantity_after' => $newQuantity,
                'note' => $note,
            ]);
        });
    }
}
