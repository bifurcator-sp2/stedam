<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('health_checks', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('check_key', 100);
            $table->string('component', 50);
            $table->string('status', 16);
            $table->smallInteger('status_code');
            $table->string('previous_status', 16)->nullable();
            $table->smallInteger('previous_status_code')->nullable();
            $table->boolean('is_change')->default(false);
            $table->text('message')->nullable();
            $table->jsonb('context')->nullable();
            $table->jsonb('labels')->nullable();
            $table->integer('duration_ms')->nullable();
            $table->timestampTz('checked_at');
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['check_key', 'checked_at'], 'health_checks_check_time_idx');
            $table->index(['component', 'checked_at'], 'health_checks_component_time_idx');
        });

        // Отдельные индексы для Grafana/алертов: частичный по событиям и BRIN
        // по времени (история append-only, обычный btree на больших объёмах
        // дороже).
        DB::statement('CREATE INDEX health_checks_changes_idx ON health_checks (checked_at DESC) WHERE is_change = TRUE');
        DB::statement('CREATE INDEX health_checks_checked_at_brin ON health_checks USING BRIN (checked_at)');

        Schema::create('health_check_states', function (Blueprint $table): void {
            $table->string('check_key', 100)->primary();
            $table->string('component', 50);
            $table->string('status', 16);
            $table->smallInteger('status_code');
            $table->string('previous_status', 16)->nullable();
            $table->timestampTz('changed_at')->nullable();
            $table->timestampTz('last_checked_at');
            $table->integer('consecutive_failures')->default(0);
            $table->integer('consecutive_successes')->default(0);
            $table->timestampTz('last_notified_at')->nullable();
            $table->integer('last_duration_ms')->nullable();
            $table->text('message')->nullable();
            $table->jsonb('context')->nullable();
            $table->jsonb('labels')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('health_check_states');
        Schema::dropIfExists('health_checks');
    }
};
