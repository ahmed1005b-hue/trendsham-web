<?php

namespace App\Models;

use App\Support\AppCache;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PlatformSetting extends Model
{
    protected $fillable = ['commission_rate', 'story_fee', 'loyalty_enabled', 'loyalty_spend_per_point',
        'loyalty_point_value', 'loyalty_min_redeem', 'loyalty_expiry_months', 'loyalty_coupon_valid_days',
        'returns_window_days', 'returns_seller_response_days', 'returns_dispute_days', 'returns_ship_back_days',
        'social_instagram', 'social_facebook', 'social_tiktok', 'social_x', 'social_whatsapp',
        'shipping_parcel_fee', 'shipping_heavy_parcel_fee', 'shipping_home_extra',
        'seller_debt_limit', 'self_delivery_min_orders', 'sham_cash_wallet', 'sham_cash_holder', 'usd_rate'];

    /**
     * حسابات المتجر على مواقع التواصل بالترتيب الظاهر أسفل الموقع.
     *
     * @var array<string, array{label: string, icon: string, host: string}>
     */
    public const SOCIAL = [
        'social_instagram' => ['label' => 'إنستغرام', 'icon' => 'bi-instagram', 'host' => 'instagram.com'],
        'social_facebook' => ['label' => 'فيسبوك', 'icon' => 'bi-facebook', 'host' => 'facebook.com'],
        'social_tiktok' => ['label' => 'تيك توك', 'icon' => 'bi-tiktok', 'host' => 'tiktok.com'],
        'social_x' => ['label' => 'X', 'icon' => 'bi-twitter-x', 'host' => 'x.com'],
    ];

    /**
     * قواعد روابط التواصل لصفحة الإعدادات في الموقع والتطبيق: رابط https لنفس الموقع، وواتساب أرقاماً دولية.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function socialRules(): array
    {
        $rules = [];
        foreach (self::SOCIAL as $field => $meta) {
            $rules[$field] = ['bail', 'sometimes', 'nullable', 'string', 'max:255', 'url:https', self::hostRule($meta['host'], $meta['label'])];
        }
        $rules['social_whatsapp'] = ['sometimes', 'nullable', 'digits_between:8,15'];

        return $rules;
    }

    /** @return array<string, string> */
    public static function socialMessages(): array
    {
        return [
            'url' => __('اكتب الرابط كاملاً ويبدأ بـ https://'),
            'social_whatsapp.digits_between' => __('اكتب رقم واتساب مع رمز الدولة، مثل 963912345678.'),
        ];
    }

    /** الرقم يُكتب كيفما كان (+963 9xx أو 09xx) ويُحفظ أرقاماً دولية فقط. */
    public static function normalizeWhatsapp(Request $request): void
    {
        if (! $request->filled('social_whatsapp')) {
            return;
        }
        $digits = preg_replace('/\D/', '', (string) $request->input('social_whatsapp'));
        $digits = match (true) {
            str_starts_with($digits, '00') => substr($digits, 2),
            str_starts_with($digits, '0') => '963'.substr($digits, 1),
            default => $digits,
        };
        $request->merge(['social_whatsapp' => $digits]);
    }

    /** الرابط يجب أن يكون لنفس الموقع (مثلاً رابط تيك توك في خانة تيك توك). */
    private static function hostRule(string $host, string $label): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($host, $label) {
            $actual = strtolower((string) parse_url((string) $value, PHP_URL_HOST));
            $allowed = $host === 'x.com' ? ['x.com', 'twitter.com'] : [$host];
            foreach ($allowed as $domain) {
                if ($actual === $domain || str_ends_with($actual, '.'.$domain)) {
                    return;
                }
            }
            $fail(__('هذا ليس رابط :site.', ['site' => __($label)]));
        };
    }

    /** الإعدادات من الكاش؛ تُمسح فور حفظ أي تعديل عليها. */
    public static function current(): self
    {
        return Cache::rememberForever(AppCache::SETTINGS,
            fn () => static::query()->firstOrCreate([], ['commission_rate' => 10]));
    }

    protected static function booted(): void
    {
        static::saved(fn () => AppCache::forgetSettings());
        static::deleted(fn () => AppCache::forgetSettings());
    }

    /**
     * الروابط المكتوبة فقط؛ الحساب الفارغ لا تظهر أيقونته.
     *
     * @return list<array{label: string, icon: string, url: string}>
     */
    public function socialLinks(): array
    {
        $links = [];
        foreach (self::SOCIAL as $field => $meta) {
            if ($this->{$field}) {
                $links[] = ['label' => $meta['label'], 'icon' => $meta['icon'], 'url' => $this->{$field}];
            }
        }
        if ($this->social_whatsapp) {
            $links[] = ['label' => 'واتساب', 'icon' => 'bi-whatsapp', 'url' => 'https://wa.me/'.$this->social_whatsapp];
        }

        return $links;
    }

    public function getFormattedStoryFeeAttribute(): string
    {
        return number_format($this->story_fee / 100).' ل.س';
    }
}
