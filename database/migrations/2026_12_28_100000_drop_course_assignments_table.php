<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Удаление legacy-таблицы назначений курса.
 *
 * Контур CourseAssignment полностью заменён записью через планы расписания
 * (plane_schedules_users). Данные course_assignments не мигрировались —
 * таблица больше не используется.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('course_assignments');
    }

    public function down(): void
    {
        // Восстановление legacy-структуры не предусмотрено: контур удалён.
    }
};
