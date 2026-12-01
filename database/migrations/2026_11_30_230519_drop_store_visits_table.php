<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * جدول زيارات قديم كان يكتبه مسار مهمل (POST /api/v1/admin/store/visit) ولا يقرؤه شيء.
 * زيارات المتاجر الفعلية في storefront_visits.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('store_visits');
    }

    public function down(): void
    {
        Schema::create('store_visits', function (Blueprint $table) {
            $table->id();
            $table->string('url_visited');
            $table->timestamps();
        });
    }
};
