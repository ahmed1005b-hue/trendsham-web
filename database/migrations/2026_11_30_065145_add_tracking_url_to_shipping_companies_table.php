<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * رابط تتبع لكل شركة شحن: قالب فيه {number} مكان رقم التتبع، ليفتح الزبون صفحة الشركة مباشرة.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipping_companies', function (Blueprint $table) {
            $table->string('tracking_url', 500)->nullable()->after('phone');
        });
    }

    public function down(): void
    {
        Schema::table('shipping_companies', function (Blueprint $table) {
            $table->dropColumn('tracking_url');
        });
    }
};
