<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * الدفع بتحويل شام كاش: محفظة المنصة في الإعدادات، والطريقة الجديدة في الدفعات،
 * ورقم عملية التحويل الذي يكتبه الزبون ليطابقه الفريق قبل تأكيد الدفع.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_settings', function (Blueprint $table) {
            $table->string('sham_cash_wallet', 64)->nullable();
            $table->string('sham_cash_holder', 100)->nullable();
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->enum('method', ['cash_on_delivery', 'card', 'wallet', 'sham_cash'])->change();
            $table->string('payer_reference', 64)->nullable()->after('transaction_ref');
            $table->timestamp('payer_reference_at')->nullable()->after('payer_reference');
        });
    }

    public function down(): void
    {
        // دفعات شام كاش (إن وُجدت) تُحفظ كمحفظة إلكترونية قبل إزالة القيمة من القائمة
        DB::table('payments')->where('method', 'sham_cash')->update(['method' => 'wallet']);

        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['payer_reference', 'payer_reference_at']);
            $table->enum('method', ['cash_on_delivery', 'card', 'wallet'])->change();
        });

        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn(['sham_cash_wallet', 'sham_cash_holder']);
        });
    }
};
