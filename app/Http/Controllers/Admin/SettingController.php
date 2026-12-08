<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PlatformSetting;
use App\Models\Product;
use App\Services\PlatformSettingsUpdater;
use Illuminate\Http\Request;

class SettingController extends Controller
{
    public function edit()
    {
        return view('admin.settings.edit', [
            'setting' => PlatformSetting::current(),
            'usdProductsCount' => Product::whereNotNull('usd_price')->count(),
        ]);
    }

    public function update(Request $request, PlatformSettingsUpdater $settings)
    {
        $settings->update($request);

        return back()->with('success', 'تم تحديث الإعدادات.');
    }
}
