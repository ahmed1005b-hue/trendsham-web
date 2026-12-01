<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * فهارس للقوائم الأكثر طلباً: المنتجات الظاهرة الأحدث، الطلبات حسب الحالة والتاريخ، والطرود حسب الحالة.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->index(['status', 'admin_approved_at', 'created_at'], 'products_status_approved_created_index');
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->index(['status', 'created_at'], 'orders_status_created_index');
        });
        Schema::table('shipments', function (Blueprint $table) {
            $table->index('status', 'shipments_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropIndex('shipments_status_index');
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_status_created_index');
        });
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex('products_status_approved_created_index');
        });
    }
};
