<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Назначение типа урока: занятие или задание.
 *
 *  - session    — ставится в расписание, влияет на продолжительность курса;
 *  - assignment — не ставится в расписание, не влияет на продолжительность,
 *                 но входит в последовательность и прогресс курса.
 *
 * Значения фиксированы CHECK-ом. Классификация хранится в справочнике,
 * а не в коде: home_work/ind_work становятся assignment бэкфиллом.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lesson_types', function (Blueprint $table) {
            $table->string('kind', 16)->default('session');
        });

        DB::table('lesson_types')
            ->whereIn('code', ['home_work', 'ind_work'])
            ->update(['kind' => 'assignment']);

        DB::statement(
            'ALTER TABLE lesson_types '
            . 'ADD CONSTRAINT lesson_types_kind_check '
            . "CHECK (kind IN ('session', 'assignment'))"
        );
    }

    public function down(): void
    {
        DB::statement(
            'ALTER TABLE lesson_types '
            . 'DROP CONSTRAINT IF EXISTS lesson_types_kind_check'
        );

        Schema::table('lesson_types', function (Blueprint $table) {
            $table->dropColumn('kind');
        });
    }
};
