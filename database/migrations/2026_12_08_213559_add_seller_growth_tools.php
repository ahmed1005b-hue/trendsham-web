<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * أدوات نمو البائع:
 * - search_logs: ما يبحث عنه الزبائن، مجمّعاً لكل كلمة في اليوم (بلا هوية الزبون).
 * - shipments.review_reminded_at: تذكير الزبون بالتقييم مرة واحدة لكل طرد مُسلَّم.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('search_logs', function (Blueprint $table) {
            $table->id();
            $table->string('term', 100);
            $table->date('day');
            $table->unsignedInteger('searches')->default(0);
            $table->unsignedInteger('empty_searches')->default(0);
            $table->unique(['term', 'day']);
            $table->index('day');
        });

        Schema::table('shipments', function (Blueprint $table) {
            $table->timestamp('review_reminded_at')->nullable()->after('delivered_at');
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropColumn('review_reminded_at');
        });

        Schema::dropIfExists('search_logs');
    }
};
