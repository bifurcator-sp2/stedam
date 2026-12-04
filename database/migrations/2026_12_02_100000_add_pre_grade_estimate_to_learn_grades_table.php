<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Детализация предварительной оценки урока.
 *
 * pre_grade_estimate — результат LessonPreGradeEstimator::estimate()->toArray():
 * ровно та форма, что отдаёт GET/POST /api/courses/pre-grade-estimate фронту
 * (score / confidence / total_weight / rows). Служебный pre_grade_info
 * остаётся «сырым» ответом нейросети по заданиям; pre_grade_estimate — это
 * уже посчитанная методика (в т.ч. таблица «Методика предварительного
 * оценивания» для GradeRender.vue).
 *
 * Колонка — JSONB (нативный тип PostgreSQL).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('learn_grades', function (Blueprint $table) {
            $table->jsonb('pre_grade_estimate')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('learn_grades', function (Blueprint $table) {
            $table->dropColumn('pre_grade_estimate');
        });
    }
};
