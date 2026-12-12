<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('health_checks_daily', function (Blueprint $table): void {
            $table->bigIncrements('id');

            // День в UTC: checked_at хранится как timestamptz, поэтому
            // границы суток фиксированы и не зависят от таймзоны сессии БД.
            $table->date('day');
            $table->string('check_key', 100);
            $table->string('component', 50);

            // Сколько раз чекер прогнался за день и как распределились
            // эффективные статусы.
            $table->integer('runs');
            $table->integer('ok_count')->default(0);
            $table->integer('warning_count')->default(0);
            $table->integer('critical_count')->default(0);
            $table->integer('unknown_count')->default(0);
            $table->integer('changes_count')->default(0);

            // Статистика длительности за день.
            $table->integer('avg_duration_ms')->nullable();
            $table->integer('min_duration_ms')->nullable();
            $table->integer('max_duration_ms')->nullable();

            $table->timestampTz('first_checked_at')->nullable();
            $table->timestampTz('last_checked_at')->nullable();
            $table->string('last_status', 16)->nullable();
            $table->smallInteger('last_status_code')->nullable();
            $table->text('last_message')->nullable();

            $table->timestampsTz();

            // Одна строка на чекер в сутки; upsert делает повторный прогон
            // агрегации идемпотентным.
            $table->unique(['check_key', 'day'], 'health_checks_daily_check_day_uq');
            $table->index('day', 'health_checks_daily_day_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('health_checks_daily');
    }
};
