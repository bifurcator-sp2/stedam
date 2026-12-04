<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * grader_comment: string → JSONB.
 *
 * В колонке хранится массив штрихов-комментариев преподавателя к ответам
 * ученика (по заданию — как в Grades), а не плоский текст.
 * Старые значения '""' не переносятся — колонка пересоздаётся пустой.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('learn_grades', function (Blueprint $table) {
            $table->dropColumn('grader_comment');
        });

        Schema::table('learn_grades', function (Blueprint $table) {
            $table->jsonb('grader_comment')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('learn_grades', function (Blueprint $table) {
            $table->dropColumn('grader_comment');
        });

        Schema::table('learn_grades', function (Blueprint $table) {
            $table->string('grader_comment')->default('');
        });
    }
};
