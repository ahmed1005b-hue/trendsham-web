<?php

namespace App\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * تأكيد كلمة السر قبل خطوة حساسة (تغيير البريد، إضافة حساب استلام الأرباح).
 * حساب يدخل برمز SMS بلا كلمة سر لا يُطلب منه شيء (نفس قاعدة إيقاف الحساب وحذفه).
 */
final class PasswordConfirmation
{
    /** @throws ValidationException */
    public static function confirm(User $user, ?string $password, string $field = 'current_password'): void
    {
        if ($user->password === null) {
            return;
        }
        if ($password === null || $password === '' || ! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages([$field => __('اكتب كلمة السر الحالية لتأكيد هذا التغيير.')]);
        }
    }
}
