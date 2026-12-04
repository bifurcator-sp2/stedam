<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Оценка прохождения переехала в learn_grades (grade / pre_grade).
 * Денормализованная колонка learns.score больше не используется
 * и удаляется.
 */
return new class extends Migration
{
    public function up(): void
    {
        // На чистой БД score уже нет (убран из create_learns_table) —
        // миграция нужна только для существующих инсталляций.
        if (!Schema::hasColumn('learns', 'score')) {
            return;
        }

        Schema::table('learns', function (Blueprint $table) {
            $table->dropColumn('score');
        });
    }

    public function down(): void
    {
        Schema::table('learns', function (Blueprint $table) {
            $table->float('score')->nullable()->default(null);
        });
    }
};
