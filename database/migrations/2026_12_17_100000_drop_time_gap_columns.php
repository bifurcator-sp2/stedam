<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Удаление time_gap из схемы курсов (срез S0, docs/scheduler.md §2.8).
 *
 * Пауза между уроками потеряла смысл после перехода к планированию через
 * учебные планы. Колонки удаляются:
 *   - lesson_types.time_gap;
 *   - course_theme_lessons.time_gap;
 *   - courses.time_gap_multipler.
 *
 * Старые миграции не переписываются: колонки удаляются этой миграцией.
 * CHECK-констрейнты снимаются явно до удаления колонок, чтобы down() мог
 * восстановить схему в том же виде.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            'ALTER TABLE course_theme_lessons '
            . 'DROP CONSTRAINT IF EXISTS course_theme_lessons_time_gap_check'
        );

        DB::statement(
            'ALTER TABLE courses '
            . 'DROP CONSTRAINT IF EXISTS courses_time_gap_multipler_check'
        );

        Schema::table('lesson_types', function (Blueprint $table) {
            $table->dropColumn('time_gap');
        });

        Schema::table('course_theme_lessons', function (Blueprint $table) {
            $table->dropColumn('time_gap');
        });

        Schema::table('courses', function (Blueprint $table) {
            $table->dropColumn('time_gap_multipler');
        });
    }

    public function down(): void
    {
        Schema::table('lesson_types', function (Blueprint $table) {
            $table->integer('time_gap')->default(12);
        });

        Schema::table('course_theme_lessons', function (Blueprint $table) {
            $table->integer('time_gap')->default(2);
        });

        Schema::table('courses', function (Blueprint $table) {
            $table->float('time_gap_multipler')->default(1.0);
        });

        DB::statement(
            'ALTER TABLE courses '
            . 'ALTER COLUMN time_gap_multipler SET NOT NULL'
        );

        DB::statement(
            'ALTER TABLE course_theme_lessons '
            . 'ADD CONSTRAINT course_theme_lessons_time_gap_check '
            . 'CHECK (time_gap >= 0)'
        );

        DB::statement(
            'ALTER TABLE courses '
            . 'ADD CONSTRAINT courses_time_gap_multipler_check '
            . 'CHECK (time_gap_multipler >= 0 AND time_gap_multipler <= 100)'
        );
    }
};
