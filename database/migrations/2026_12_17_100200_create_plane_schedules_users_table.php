<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Записи учеников на учебные планы (docs/scheduler.md §2.3.3, §2.7).
 *
 * completion/grade — производные агрегаты по learns плана; рассчитаны в
 * [0..1] и пересчитываются Application-слоем. Активная запись уникальна по
 * паре (план, ученик).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plane_schedules_users', function (Blueprint $table) {
            $table->id();

            $table->foreignId('plane_schedule_id')
                ->constrained('plane_schedules')
                ->cascadeOnDelete();

            $table->foreignId('user_id')
                ->constrained('users')
                ->cascadeOnDelete();

            $table->foreignId('scheduler_id')
                ->constrained('users')
                ->restrictOnDelete();

            $table->float('completion')->default(0);
            $table->float('grade')->default(0);

            $table->timestampsTz();
            $table->softDeletesTz();

            $table->index('user_id', 'plane_schedules_users_user_idx');
            $table->index('plane_schedule_id', 'plane_schedules_users_plan_idx');
        });

        DB::statement(
            'ALTER TABLE plane_schedules_users '
            . 'ADD CONSTRAINT plane_schedules_users_completion_check '
            . 'CHECK (completion >= 0 AND completion <= 1)'
        );
        DB::statement(
            'ALTER TABLE plane_schedules_users '
            . 'ADD CONSTRAINT plane_schedules_users_grade_check '
            . 'CHECK (grade >= 0 AND grade <= 1)'
        );

        DB::statement(
            'CREATE UNIQUE INDEX plane_schedules_users_active_unique '
            . 'ON plane_schedules_users (plane_schedule_id, user_id) '
            . 'WHERE deleted_at IS NULL'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('plane_schedules_users');
    }
};
