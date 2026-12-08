<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * السعر بالدولار: البائع يكتب سعر المنتج بالدولار (بالسنت)، والموقع يحسب سعره بالليرة
 * من سعر الدولار الذي يضعه المدير (ليرة لكل دولار)، ويعيد الحساب كلما تغيّر.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedBigInteger('usd_price')->nullable()->after('compare_at_price');
            $table->unsignedBigInteger('usd_compare_at_price')->nullable()->after('usd_price');
        });

        Schema::table('platform_settings', function (Blueprint $table) {
            $table->unsignedInteger('usd_rate')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['usd_price', 'usd_compare_at_price']);
        });

        Schema::table('platform_settings', function (Blueprint $table) {
            $table->dropColumn('usd_rate');
        });
    }
};
