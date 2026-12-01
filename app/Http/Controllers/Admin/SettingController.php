<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PlatformSetting;
use App\Returns\ReturnSettings;
use Illuminate\Http\Request;

class SettingController extends Controller
{
    /** أجور الشحن مع كرم وحد دين البائع، تُكتب بالليرة وتُحفظ بالوحدة الصغرى. */
    private const SHIPPING_FEES = ['shipping_parcel_fee', 'shipping_heavy_parcel_fee', 'shipping_home_extra', 'seller_debt_limit'];

    public function edit()
    {
        return view('admin.settings.edit', ['setting' => PlatformSetting::current()]);
    }

    public function update(Request $request)
    {
        PlatformSetting::normalizeWhatsapp($request);

        $validated = $request->validate([
            'commission_rate' => ['required', 'integer', 'min:0', 'max:100'],
            'story_fee' => ['required', 'numeric', 'min:0'],
            ...array_fill_keys(self::SHIPPING_FEES, ['sometimes', 'required', 'numeric', 'min:0', 'max:100000000']),
            ...array_fill_keys(array_keys(ReturnSettings::DEFAULTS), ['sometimes', 'required', 'integer', 'min:1', 'max:365']),
            ...PlatformSetting::socialRules(),
            'self_delivery_min_orders' => ['sometimes', 'required', 'integer', 'min:0', 'max:1000'],
        ], PlatformSetting::socialMessages());

        PlatformSetting::current()->update([
            'commission_rate' => $validated['commission_rate'],
            'story_fee' => (int) round($validated['story_fee'] * 100),
            ...array_map(fn ($lira) => (int) round($lira * 100), array_intersect_key($validated, array_flip(self::SHIPPING_FEES))),
            ...array_intersect_key($validated, ReturnSettings::DEFAULTS),
            ...array_intersect_key($validated, PlatformSetting::SOCIAL + ['social_whatsapp' => true, 'self_delivery_min_orders' => true]),
        ]);

        return back()->with('success', 'تم تحديث الإعدادات.');
    }
}
