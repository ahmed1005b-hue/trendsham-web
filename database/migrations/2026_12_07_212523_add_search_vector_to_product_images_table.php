<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * البحث بالصورة: بصمة كل صورة منتج (512 رقماً من نموذج CLIP، مخزّنة base64)،
 * ومسار الصورة التي حُسبت منها: إذا تغيّرت الصورة (استوديو الصور) تُحسب من جديد.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_images', function (Blueprint $table) {
            $table->text('search_vector')->nullable()->after('original_path');
            $table->string('search_vector_path')->nullable()->after('search_vector');
        });
    }

    public function down(): void
    {
        Schema::table('product_images', function (Blueprint $table) {
            $table->dropColumn(['search_vector', 'search_vector_path']);
        });
    }
};
