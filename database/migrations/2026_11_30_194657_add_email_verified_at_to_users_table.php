<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * تأكيد البريد: الدخول عبر Google/Facebook لا يُربط بحساب موجود إلا إن كان بريده مؤكَّداً،
 * وإلا استطاع من سجّل ببريد غيره أن يستولي على حساب صاحبه الحقيقي حين يدخل بـ Google.
 * الحسابات المربوطة اجتماعياً بنفس البريد أكّدته عند المزوّد فتُعلَّم مؤكَّدة.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('email_verified_at')->nullable()->after('email');
        });

        $linkedUserIds = DB::table('social_accounts')
            ->join('users', 'users.id', '=', 'social_accounts.user_id')
            ->whereNotNull('users.email')
            ->whereRaw('LOWER(social_accounts.email) = LOWER(users.email)')
            ->pluck('users.id');

        DB::table('users')->whereIn('id', $linkedUserIds)->update(['email_verified_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('email_verified_at');
        });
    }
};
