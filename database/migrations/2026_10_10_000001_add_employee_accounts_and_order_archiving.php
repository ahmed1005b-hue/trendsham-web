<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role')->default('customer')->change();
            $table->string('employee_status')->nullable()->after('status');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('archived_at');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('employee_status');
        });

        // القائمة القديمة لا تعرف «موظف»: يصير حسابه حساب عميل بلا صلاحيات بدل أن يفشل الرجوع
        DB::table('users')->whereNotIn('role', ['admin', 'seller', 'customer'])->update(['role' => 'customer']);
        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['admin', 'seller', 'customer'])->default('customer')->change();
        });
    }
};
