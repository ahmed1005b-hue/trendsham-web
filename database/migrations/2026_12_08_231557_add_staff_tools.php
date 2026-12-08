<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * أدوات فريق المنصة: استلام المهمة (كي لا يعمل موظفان على نفس الشيء)، الردود الجاهزة،
 * ملاحظات تسليم الوردية، ودليل الموظف مع خطوات كل حالة.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_claims', function (Blueprint $table) {
            $table->id();
            $table->string('item_type', 20);
            $table->unsignedBigInteger('item_id');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['item_type', 'item_id']);
        });

        Schema::create('staff_replies', function (Blueprint $table) {
            $table->id();
            $table->string('title', 80);
            $table->text('body');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('shift_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('done')->nullable();
            $table->text('pending')->nullable();
            $table->timestamps();
            $table->index('created_at');
        });

        Schema::create('staff_guides', function (Blueprint $table) {
            $table->id();
            $table->string('title', 120);
            $table->string('section', 20)->nullable();
            $table->text('steps');
            $table->unsignedInteger('position')->default(0);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        $now = now();
        $guides = [
            ['زبون بدو يرجّع منتج مكسور', 'returns', [
                'افتح الطلب من «المرتجعات».',
                'اقرأ سبب الإرجاع وشوف صور الزبون.',
                'إذا الضرر واضح: اقبل الإرجاع.',
                'إذا ما في دليل: ارفض واكتب السبب بوضوح.',
                'لما يوصل المنتج: اكبس «استُلم المنتج».',
                'رجوع المصاري بيسجّله المدير.',
            ]],
            ['طلب متأخر', 'orders', [
                'افتح «طلبات متأخرة».',
                'شوف أي طرد لسا ما انشحن.',
                'تواصل مع البائع واسأله ليش تأخر.',
                'إذا البائع ما رد خلال يوم: خبّر المدير.',
                'اكتب شو صار بتسليم الوردية.',
            ]],
            ['مراجعة منتج جديد', 'products', [
                'الصور واضحة وبتشبه المنتج.',
                'الاسم والوصف مطابقين للصور.',
                'السعر معقول.',
                'القسم صحيح.',
                'إذا في مشكلة: ارفض واكتب السبب، كرمال البائع يصلّحها.',
            ]],
            ['زبون طلب يحكي مع موظف', 'chats', [
                'رد خلال دقائق.',
                'استعمل الردود الجاهزة للأسئلة المتكررة.',
                'إذا السؤال عن طلب: اطلب رقم الطلب ودوّر عليه بالبحث السريع.',
                'لما تخلص: سكّر المحادثة.',
            ]],
            ['بائع بيسأل عن سحب أرباحه', 'support', [
                'الأرباح بتنضاف للمحفظة بعد تسليم الطلب للزبون.',
                'ما بتنسحب إلا بعد ما تخلص مدة الإرجاع.',
                'البائع بيشوف المبلغ المحجوز وتاريخ فكّه بصفحة المحفظة.',
                'طلبات السحب بيوافق عليها المدير.',
            ]],
        ];
        foreach ($guides as $position => [$title, $section, $steps]) {
            DB::table('staff_guides')->insert([
                'title' => $title,
                'section' => $section,
                'steps' => implode("\n", $steps),
                'position' => $position,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_guides');
        Schema::dropIfExists('shift_notes');
        Schema::dropIfExists('staff_replies');
        Schema::dropIfExists('staff_claims');
    }
};
