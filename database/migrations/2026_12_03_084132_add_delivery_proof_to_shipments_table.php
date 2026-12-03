<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إثبات التسليم: رمز استلام يعطيه الزبون للمندوب، أو صورة الطرد عند التسليم.
     * delivery_proof: code | photo | staff (سجّله فريق المنصة من تأكيد شركة الشحن).
     */
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->char('delivery_code', 4)->nullable()->after('tracking_number');
            $table->string('delivery_proof', 10)->nullable()->after('delivered_at');
            $table->string('delivery_photo_path')->nullable()->after('delivery_proof');
            $table->foreignId('delivered_by')->nullable()->after('delivery_photo_path')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('delivered_by');
            $table->dropColumn(['delivery_code', 'delivery_proof', 'delivery_photo_path']);
        });
    }
};
