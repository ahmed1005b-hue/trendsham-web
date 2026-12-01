<?php

namespace App\Services;

use App\Auth\PasswordConfirmation;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * بيانات الحساب وكلمة السر (الموقع والتطبيق) بنفس القواعد:
 *  - تغيير البريد يحتاج كلمة السر الحالية (البريد يفتح استعادة كلمة السر).
 *  - الصورة الشخصية يُعاد رسمها، والقديمة تُحذف بعد الحفظ فقط.
 *  - كلمة سر جديدة قوية، ولا تتغير دون الحالية الصحيحة.
 * إنهاء الجلسات بعد تغيير كلمة السر يبقى في كل واجهة (جلسة الموقع أو رمز التطبيق الحالي).
 */
class UserProfileUpdater
{
    public function __construct(private readonly ImageUploadService $imageUploadService) {}

    /**
     * @param  string  $passwordField  اسم حقل كلمة السر لتأكيد تغيير البريد (الموقع email_password، التطبيق current_password)
     *
     * @throws ValidationException
     */
    public function update(Request $request, User $user, string $passwordField): User
    {
        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:500'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            $passwordField => ['nullable', 'string'],
            'country_code' => ['nullable', 'string', 'max:8'],
            'national_number' => ['nullable', 'string', 'max:32'],
            'birth_date' => ['nullable', 'date', 'before:today'],
            'city' => ['nullable', 'string', 'max:255'],
            'gender' => ['nullable', Rule::in(['male', 'female'])],
            'avatar' => ImageUploadService::validationRules(required: false),
        ], ImageUploadService::validationMessages('avatar'));

        // تغيير البريد يفتح استعادة كلمة السر عليه: لا يُغيَّر دون تأكيد صاحب الحساب
        if (mb_strtolower(trim($validated['email'])) !== mb_strtolower((string) $user->email)) {
            PasswordConfirmation::confirm($user, $validated[$passwordField] ?? null, $passwordField);
        }
        unset($validated[$passwordField]);

        $oldAvatar = $user->avatar;
        if ($request->hasFile('avatar')) {
            $avatar = $this->imageUploadService->store($request->file('avatar'), 'avatars');
            if ($avatar === null) {
                throw ValidationException::withMessages(['avatar' => 'الملف المرفوع ليس صورة صالحة.']);
            }

            $validated['avatar'] = $avatar;
        }

        $user->update($validated);
        if (isset($validated['avatar']) && $oldAvatar) {
            Storage::disk('public')->delete($oldAvatar);
        }

        return $user;
    }

    /**
     * يتحقق من كلمة السر الحالية ويحفظ الجديدة، ويُرجعها نصاً (للموقع: إخراج الأجهزة الأخرى).
     *
     * @throws ValidationException
     */
    public function changePassword(Request $request, User $user): string
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'confirmed', Password::min(8)->mixedCase()->numbers()->symbols()],
        ], [
            'password.confirmed' => 'تأكيد كلمة السر الجديدة غير مطابق.',
        ]);

        if (! Hash::check($validated['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'كلمة السر الحالية غير صحيحة.']);
        }

        $user->update(['password' => $validated['password']]);

        return $validated['password'];
    }
}
