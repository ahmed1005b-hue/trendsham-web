<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * سطر واحد في السلة لكل (زبون، منتج، لون/مقاس) حتى للمنتج بلا لون/مقاس:
 * القيد القديم يشمل variant_id الفارغ (NULL) وMariaDB لا تعدّ قيم NULL متكررة،
 * فكانت ضغطتان سريعتان تنشئان سطرين للمنتج نفسه ويتجاوز الطلب المخزون.
 * variant_key = COALESCE(variant_id, 0) يدخل القيد بدل variant_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->mergeDuplicates();

        Schema::table('cart_items', function (Blueprint $table) {
            $table->unsignedBigInteger('variant_key')->storedAs('COALESCE(`variant_id`, 0)')->after('variant_id');
        });
        Schema::table('cart_items', function (Blueprint $table) {
            $table->unique(['user_id', 'product_id', 'variant_key'], 'cart_items_user_product_variant_key_unique');
        });
        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropUnique('cart_items_user_product_variant_unique');
        });
    }

    public function down(): void
    {
        Schema::table('cart_items', function (Blueprint $table) {
            $table->unique(['user_id', 'product_id', 'variant_id'], 'cart_items_user_product_variant_unique');
        });
        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropUnique('cart_items_user_product_variant_key_unique');
        });
        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropColumn('variant_key');
        });
    }

    /** يدمج الأسطر المكررة في أقدمها: تُجمع الكميات ويُحذف الباقي. */
    private function mergeDuplicates(): void
    {
        $groups = DB::table('cart_items')
            ->selectRaw('user_id, product_id, COALESCE(variant_id, 0) as variant_key, MIN(id) as keep_id, SUM(quantity) as total_quantity')
            ->groupBy('user_id', 'product_id', DB::raw('COALESCE(variant_id, 0)'))
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($groups as $group) {
            DB::table('cart_items')->where('id', $group->keep_id)->update(['quantity' => (int) $group->total_quantity]);
            DB::table('cart_items')
                ->where('user_id', $group->user_id)
                ->where('product_id', $group->product_id)
                ->whereRaw('COALESCE(variant_id, 0) = ?', [$group->variant_key])
                ->where('id', '!=', $group->keep_id)
                ->delete();
        }
    }
};
