<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ShippingCompany extends Model
{
    use SoftDeletes;

    /** مكان رقم التتبع داخل رابط تتبع الشركة */
    public const NUMBER_PLACEHOLDER = '{number}';

    protected $fillable = ['name', 'phone', 'tracking_url', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /**
     * قواعد رابط التتبع: يبدأ بـ http(s) ويحتوي {number} مكان رقم التتبع.
     *
     * @return array<int, string>
     */
    public static function trackingUrlRules(): array
    {
        return ['nullable', 'string', 'max:500', 'regex:/^https?:\/\/[^\s<>"]+$/i', 'regex:/\{number\}/'];
    }

    /** رابط صفحة تتبع الطرد عند الشركة، أو null إن لم يكن لها رابط أو لا يوجد رقم. */
    public function trackingUrlFor(?string $trackingNumber): ?string
    {
        $number = trim((string) $trackingNumber);
        if (! $this->tracking_url || $number === '') {
            return null;
        }

        return str_replace(self::NUMBER_PLACEHOLDER, rawurlencode($number), $this->tracking_url);
    }
}
