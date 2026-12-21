<?php

use App\Domain\LearningDomains\Enums\DomainType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Домены обучения (docs/scheduler.md §2.3.1, §2.7).
 *
 * personal и group.teacher создаются автоматически и существуют в одном
 * экземпляре на владельца; уникальность держится частичными индексами
 * (soft delete у доменов нет — они не удаляются, а блокируются планами).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('learn_domains', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained('users')
                ->cascadeOnDelete();

            $table->string('type', 32);
            $table->string('timezone', 64);

            // Метка последнего локального дня, планирование которого завершено
            // полностью. Заполняет дневной крон (этап 3).
            $table->timestampTz('scheduled_date')->nullable();

            $table->string('title');
            $table->text('description')->nullable();

            // Правила расписания домена (формат v1, docs/scheduler.md §2.4.2).
            // Один набор правил на домен; по умолчанию — не более 12 часов в день.
            $table->jsonb('rules')
                ->default('{"version":1,"limits":{"max_minutes_per_day":720}}');

            $table->timestampsTz();

            $table->index(['user_id', 'type'], 'learn_domains_user_type_idx');
            $table->index('type', 'learn_domains_type_idx');
        });

        DB::statement(
            'ALTER TABLE learn_domains '
            . "ADD CONSTRAINT learn_domains_type_check CHECK (type IN ('"
            . implode("','", DomainType::values())
            . "'))"
        );

        // Ровно один personal и один group.teacher на пользователя.
        DB::statement(
            "CREATE UNIQUE INDEX learn_domains_personal_user_unique "
            . "ON learn_domains (user_id) WHERE type = 'personal'"
        );
        DB::statement(
            "CREATE UNIQUE INDEX learn_domains_group_teacher_user_unique "
            . "ON learn_domains (user_id) WHERE type = 'group.teacher'"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('learn_domains');
    }
};
