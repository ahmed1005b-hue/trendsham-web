<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * سعر الوحدة في السلة بنفس حجم سعر المنتج (BIGINT بالوحدة الصغرى):
 * INT لا يتسع لأكثر من ~42 مليون ل.س، فكانت إضافة منتج أغلى للسلة تفشل.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cart_items', function (Blueprint $table) {
            $table->unsignedBigInteger('unit_price')->nullable()->change();
            $table->unsignedBigInteger('original_unit_price')->nullable()->change();
        });
    }

    /** الرجوع يفشل إن كان في السلة سعر أكبر من حد INT (نترك البيانات سليمة بدل قصّها). */
    public function down(): void
    {
        Schema::table('cart_items', function (Blueprint $table) {
            $table->unsignedInteger('unit_price')->nullable()->change();
            $table->unsignedInteger('original_unit_price')->nullable()->change();
        });
    }
};
