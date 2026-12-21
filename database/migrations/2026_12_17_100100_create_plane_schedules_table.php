<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Учебные планы домена (docs/scheduler.md §2.3.2, §2.7).
 *
 * date_to — расчётное и денормализованное поле: конец последнего
 * запланированного урока, интервал плана полуоткрытый [date_from, date_to).
 *
 * Жёсткий инвариант «одинаковые object в одном домене не пересекаются»
 * одновременно держим доменной проверкой и exclusion-constraint'ом ниже.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plane_schedules', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained('users')
                ->cascadeOnDelete();

            $table->foreignId('teacher_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestampTz('date_from');
            $table->integer('duration');
            $table->timestampTz('date_to');

            $table->string('object')->default('course');
            $table->unsignedBigInteger('object_id');

            $table->foreignId('learn_domain_id')
                ->constrained('learn_domains')
                ->restrictOnDelete();

            $table->jsonb('rules')->default('[]');

            $table->timestampsTz();
            $table->softDeletesTz();

            $table->index(
                ['learn_domain_id', 'date_from', 'date_to'],
                'plane_schedules_domain_dates_idx',
            );
            $table->index(['object', 'object_id'], 'plane_schedules_object_idx');
            $table->index('teacher_id', 'plane_schedules_teacher_idx');
            $table->index('deleted_at', 'plane_schedules_deleted_at_idx');
        });

        DB::statement(
            'ALTER TABLE plane_schedules '
            . 'ADD CONSTRAINT plane_schedules_duration_check CHECK (duration > 0)'
        );
        DB::statement(
            'ALTER TABLE plane_schedules '
            . 'ADD CONSTRAINT plane_schedules_dates_check CHECK (date_to > date_from)'
        );

        // Для операторов = по int/text и && по range внутри EXCLUDE.
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');

        DB::statement(
            'ALTER TABLE plane_schedules '
            . 'ADD CONSTRAINT plane_schedules_object_overlap_exclude '
            . 'EXCLUDE USING gist ('
            . 'learn_domain_id WITH =, '
            . 'object WITH =, '
            . 'object_id WITH =, '
            . "(tstzrange(date_from, date_to, '[)')) WITH &&"
            . ') WHERE (deleted_at IS NULL)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('plane_schedules');
    }
};
