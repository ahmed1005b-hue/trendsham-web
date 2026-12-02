<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** الصورة الأصلية قبل تحسينها في استوديو الصور، ليرجع لها البائع. */
    public function up(): void
    {
        Schema::table('product_images', function (Blueprint $table) {
            $table->string('original_path')->nullable()->after('path');
        });
    }

    public function down(): void
    {
        Schema::table('product_images', function (Blueprint $table) {
            $table->dropColumn('original_path');
        });
    }
};
