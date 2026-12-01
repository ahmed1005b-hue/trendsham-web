<?php

namespace App\Models;

use Carbon\Carbon;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class DailyDeal extends Model
{
    use SoftDeletes;

    /**
     * قواعد إضافة/تعديل العرض — نفسها للبائع والإدارة في الموقع والتطبيق.
     * سعر العرض الخاص (بالليرة) أكبر من صفر وأقل من سعر المنتج: لا عرض مجاني ولا عرض يرفع السعر.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function rules(Request $request): array
    {
        return [
            'product_id' => ['required', 'integer', 'exists:products,id,deleted_at,NULL'],
            'discount_percentage' => ['required', 'numeric', 'min:1', 'max:90'],
            'special_price' => ['nullable', 'numeric', 'gt:0', 'max:99999999.99', function (string $attribute, mixed $value, Closure $fail) use ($request): void {
                $price = Product::whereKey((int) $request->input('product_id'))->value('price');
                if ($price !== null && (int) round((float) $value * 100) >= (int) $price) {
                    $fail(__('سعر العرض يجب أن يكون أقل من سعر المنتج الحالي (:price ل.س).', ['price' => number_format($price / 100)]));
                }
            }],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'max_quantity' => ['nullable', 'integer', 'min:0'],
        ];
    }

    /** @return array<string, string> */
    public static function ruleMessages(): array
    {
        return ['special_price.gt' => __('سعر العرض يجب أن يكون أكبر من صفر.')];
    }

    /**
     * يمنع عرضين متداخلين زمنياً على نفس المنتج، فلا يختلف السعر المعروض عن السعر المحسوب في السلة.
     *
     * @throws ValidationException
     */
    public static function ensureNoOverlap(int $productId, string $startsAt, string $endsAt, ?int $ignoreId = null): void
    {
        $overlap = self::where('product_id', $productId)
            ->when($ignoreId, fn (Builder $query) => $query->whereKeyNot($ignoreId))
            ->where('starts_at', '<', Carbon::parse($endsAt))
            ->where('ends_at', '>', Carbon::parse($startsAt))
            ->exists();

        if ($overlap) {
            throw ValidationException::withMessages([
                'starts_at' => __('يوجد عرض آخر نشط أو قادم على هذا المنتج في نفس الفترة.'),
            ]);
        }
    }

    protected $fillable = [
        'product_id',
        'discount_percentage',
        'special_price',
        'starts_at',
        'ends_at',
        'max_quantity',
        'sold_quantity',
        'is_active',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'max_quantity' => 'integer',
        'sold_quantity' => 'integer',
        'discount_percentage' => 'decimal:2',
        'special_price' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function isActive(): bool
    {
        $now = Carbon::now();

        return $this->is_active &&
            $this->starts_at <= $now &&
            $this->ends_at >= $now &&
            ($this->max_quantity === 0 || $this->sold_quantity < $this->max_quantity);
    }

    public function getRemainingTimeAttribute(): int
    {
        $now = Carbon::now();
        if ($now < $this->starts_at) {
            return 0;
        }
        if ($now > $this->ends_at) {
            return 0;
        }

        return $now->diffInSeconds($this->ends_at);
    }

    public function getIsExpiredAttribute(): bool
    {
        return Carbon::now() > $this->ends_at || ($this->max_quantity > 0 && $this->sold_quantity >= $this->max_quantity);
    }

    /**
     * سعر العرض بالوحدة الصغرى — المصدر الوحيد لسعر العرض في الصفحات والتطبيق والسلة.
     * السعر الخاص (بالليرة) لا يتجاوز سعر المنتج أبداً، والسعر الخاص الصفري يُهمل (لا منتج مجاني).
     */
    public function getDiscountedPriceAttribute(): int
    {
        $basePrice = (int) ($this->product?->price ?? 0);
        $specialPrice = (float) ($this->special_price ?? 0);

        if ($specialPrice > 0) {
            $price = (int) round($specialPrice * 100);

            return $basePrice > 0 ? min($basePrice, $price) : $price;
        }

        $discount = max(0, min(100, (float) $this->discount_percentage));

        return max(0, (int) round($basePrice * (1 - $discount / 100)));
    }

    public function getFormattedDiscountedPriceAttribute(): string
    {
        return number_format($this->discounted_price / 100).' ل.س';
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true)
            ->where('starts_at', '<=', now())
            ->where('ends_at', '>=', now());
    }

    /** عرض قائم الآن ولم تنفد كميته — هو الذي يحدد سعر المنتج. */
    public function scopeRunning(Builder $query): Builder
    {
        return $query->active()->where(function (Builder $q) {
            $q->where('max_quantity', 0)->orWhereColumn('sold_quantity', '<', 'max_quantity');
        });
    }
}
