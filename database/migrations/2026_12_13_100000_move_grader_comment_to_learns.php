<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * grader_comment: learn_grades → learns.
 *
 * Штрихи-комментарии преподавателя к ответам ученика относятся к самому
 * прохождению, а не к строке оценки (сохраняются и до выставления оценки
 * через POST /learns/{learn}/save-comments), поэтому колонка переезжает
 * в learns.
 *
 * Порядок:
 *   1. добавляем learns.grader_comment (JSONB, nullable);
 *   2. переносим существующие данные из последней строки learn_grades
 *      каждого прохождения;
 *   3. удаляем learn_grades.grader_comment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('learns', function (Blueprint $table) {
            $table->jsonb('grader_comment')->nullable()->after('answers');
        });

        // Перенос: берём grader_comment последней строки learn_grades
        // (по тому же правилу, что и latestGrade: MAX(id) на learn).
        // Пустые/не-JSON значения пропускаем.
        DB::statement(<<<'SQL'
            UPDATE learns l
            SET grader_comment = g.grader_comment
            FROM (
                SELECT DISTINCT ON (learn_id) learn_id, grader_comment
                FROM learn_grades
                WHERE grader_comment IS NOT NULL
                ORDER BY learn_id, id DESC
            ) g
            WHERE g.learn_id = l.id
              AND g.grader_comment::text NOT IN ('null', '[]', '""')
        SQL);

        Schema::table('learn_grades', function (Blueprint $table) {
            $table->dropColumn('grader_comment');
        });
    }

    public function down(): void
    {
        Schema::table('learn_grades', function (Blueprint $table) {
            $table->jsonb('grader_comment')->nullable()->after('grader_user_id');
        });

        DB::statement(<<<'SQL'
            UPDATE learn_grades g
            SET grader_comment = l.grader_comment
            FROM learns l
            WHERE l.id = g.learn_id
              AND l.grader_comment IS NOT NULL
        SQL);

        Schema::table('learns', function (Blueprint $table) {
            $table->dropColumn('grader_comment');
        });
    }
};
