<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\PlatformSetting;
use App\Models\Product;
use App\Returns\ReturnSettings;
use App\Services\PlatformSettingsUpdater;
use Illuminate\Http\Request;

class SettingController extends Controller
{
    public function show()
    {
        $setting = PlatformSetting::current();

        return response()->json([
            'commission_rate' => $setting->commission_rate,
            'story_fee' => $setting->story_fee / 100,
            ...collect(PlatformSettingsUpdater::MONEY)->mapWithKeys(fn (string $key) => [$key => (int) $setting->getAttribute($key) / 100])->all(),
            'self_delivery_min_orders' => (int) ($setting->self_delivery_min_orders ?? 5),
            ...collect(ReturnSettings::DEFAULTS)->map(fn (int $default, string $key) => (int) ($setting->getAttribute($key) ?? $default))->all(),
            // روابط التواصل أسفل الموقع (نفس صفحة الإعدادات في الموقع)
            ...collect(array_keys(PlatformSetting::SOCIAL))->push('social_whatsapp')
                ->mapWithKeys(fn (string $key) => [$key => $setting->getAttribute($key)])->all(),
            'sham_cash_wallet' => $setting->sham_cash_wallet,
            'sham_cash_holder' => $setting->sham_cash_holder,
            'usd_rate' => $setting->usd_rate !== null ? (int) $setting->usd_rate : null,
            'usd_products_count' => Product::whereNotNull('usd_price')->count(),
        ]);
    }

    public function update(Request $request, PlatformSettingsUpdater $settings)
    {
        $settings->update($request);

        return response()->json(['message' => 'تم تحديث الإعدادات.']);
    }
}
