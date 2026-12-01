<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * استعادة كلمة السر (الموقع والتطبيق، بالبريد أو الهاتف): كلمة سر جديدة وخروج من كل مكان.
 * من سرق الجلسة أو رمز التطبيق أو كوكي «تذكرني» يفقدها مع الاستعادة.
 */
class PasswordResetter
{
    /**
     * @param  bool  $viaEmailLink  الاستعادة برابط البريد تثبت أن صاحب الحساب يملك بريده فيتأكد
     */
    public function reset(User $user, string $password, bool $viaEmailLink = false): void
    {
        $user->forceFill([
            'password' => $password,
            'remember_token' => Str::random(60),
        ]);
        if ($viaEmailLink && $user->email_verified_at === null) {
            $user->email_verified_at = now();
        }
        $user->save();

        if (filled($user->email)) {
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        }

        $user->tokens()->delete();
        DB::table('sessions')->where('user_id', $user->id)->delete();
    }
}
