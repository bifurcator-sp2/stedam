<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * grade_info: JSONB — оценки преподавателя по каждому заданию урока.
 *
 * Отдельно от grader_comment (штрихи-комментарии): grade_info приходит
 * отдельным ключом POST /learns/{learn}/grade и пишется один-в-один.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('learn_grades', function (Blueprint $table) {
            $table->jsonb('grade_info')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('learn_grades', function (Blueprint $table) {
            $table->dropColumn('grade_info');
        });
    }
};
