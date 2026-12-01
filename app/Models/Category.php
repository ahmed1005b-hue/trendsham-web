<?php

namespace App\Models;

use App\Models\Concerns\FreesUniqueValuesWhenTrashed;
use App\Support\AppCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Lang;

class Category extends Model
{
    use FreesUniqueValuesWhenTrashed, SoftDeletes;

    /** أعمدة فريدة تتحرر عند الحذف المؤقت */
    public const UNIQUE_ON_TRASH = ['slug'];

    protected $fillable = [
        'parent_id',
        'name',
        'slug',
        'image',
        'is_active',
        'sort_order',
    ];

    /** أي تعديل على الأقسام يمسح كاش الأقسام والصفحة الرئيسية فوراً. */
    protected static function booted(): void
    {
        static::saved(fn () => AppCache::forgetCategories());
        static::deleted(fn () => AppCache::forgetCategories());
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function parent()
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function children()
    {
        return $this->hasMany(Category::class, 'parent_id');
    }

    public function products()
    {
        return $this->hasMany(Product::class);
    }

    /**
     * أقسام منتجات هذه الصفحة: القسم نفسه، ومعه أقسامه الفرعية الفعّالة إن كان قسماً رئيسياً.
     *
     * @return array<int, int>
     */
    public function productCategoryIds(): array
    {
        $ids = [$this->id];
        if ($this->parent_id === null) {
            $ids = array_merge($ids, $this->children()->active()->pluck('id')->all());
        }

        return $ids;
    }

    /** اسم القسم المترجم، واسمه كما كُتب إن لم تُضف له ترجمة بعد (قسم جديد). */
    public static function translateName(string $name, ?string $locale = null): string
    {
        return Lang::has('categories.'.$name, $locale, false) ? (string) __('categories.'.$name, [], $locale) : $name;
    }

    public function translatedName(?string $locale = null): string
    {
        return self::translateName((string) $this->name, $locale);
    }

    public function scopeRoots($query)
    {
        return $query->whereNull('parent_id');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
