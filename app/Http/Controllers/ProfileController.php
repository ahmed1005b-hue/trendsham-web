<?php

namespace App\Http\Controllers;

use App\Services\UserProfileUpdater;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ProfileController extends Controller
{
    public function __construct(private readonly UserProfileUpdater $profiles) {}

    public function edit(Request $request)
    {
        return view('profile.edit', ['user' => $request->user()]);
    }

    public function update(Request $request)
    {
        $this->profiles->update($request, $request->user(), 'email_password');

        return back()->with('success', 'تم تحديث بياناتك.');
    }

    public function updatePassword(Request $request)
    {
        $password = $this->profiles->changePassword($request, $request->user());

        // إبطال كل الجلسات الأخرى المفتوحة لنفس الحساب على أجهزة ثانية بعد تغيير كلمة السر،
        // ومعها جلسات التطبيق (رموز الدخول)
        Auth::logoutOtherDevices($password);
        $request->user()->tokens()->delete();

        return back()->with('success', 'تم تغيير كلمة السر.');
    }
}
