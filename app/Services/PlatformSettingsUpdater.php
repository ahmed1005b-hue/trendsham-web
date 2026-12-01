<?php

namespace App\Services;

use App\Models\PlatformSetting;
use App\Returns\ReturnSettings;
use Illuminate\Http\Request;

/**
 * حفظ إعدادات المنصة من المدير (الموقع والتطبيق) بنفس القواعد.
 * المبالغ تُكتب بالليرة وتُحفظ بالوحدة الصغرى (×100).
 */
class PlatformSettingsUpdater
{
    /** أجور الشحن مع كرم وحد دين البائع (بالليرة في النموذج، ×100 في القاعدة). */
    public const MONEY = ['shipping_parcel_fee', 'shipping_heavy_parcel_fee', 'shipping_home_extra', 'seller_debt_limit'];

    public function update(Request $request): PlatformSetting
    {
        PlatformSetting::normalizeWhatsapp($request);

        $validated = $request->validate([
            'commission_rate' => ['required', 'integer', 'min:0', 'max:100'],
            'story_fee' => ['required', 'numeric', 'min:0'],
            ...array_fill_keys(self::MONEY, ['sometimes', 'required', 'numeric', 'min:0', 'max:100000000']),
            ...array_fill_keys(array_keys(ReturnSettings::DEFAULTS), ['sometimes', 'required', 'integer', 'min:1', 'max:365']),
            ...PlatformSetting::socialRules(),
            'self_delivery_min_orders' => ['sometimes', 'required', 'integer', 'min:0', 'max:1000'],
        ], PlatformSetting::socialMessages());

        $setting = PlatformSetting::current();
        $setting->update([
            'commission_rate' => $validated['commission_rate'],
            'story_fee' => (int) round($validated['story_fee'] * 100),
            ...array_map(fn ($lira) => (int) round($lira * 100), array_intersect_key($validated, array_flip(self::MONEY))),
            ...array_intersect_key($validated, ReturnSettings::DEFAULTS),
            ...array_intersect_key($validated, PlatformSetting::SOCIAL + ['social_whatsapp' => true, 'self_delivery_min_orders' => true]),
        ]);

        return $setting;
    }
}
