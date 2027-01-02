<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Реестр трат OpenAI-совместимых моделей.
 *
 * Одна строка — один вызов модели задачей:
 *  provider/model — провайдер из config/ai.php и модель;
 *  task           — FQCN класса-задачи;
 *  object/object_id — полиморфная привязка (learn_grade / id);
 *  spent_tokens   — суммарно, плюс разбивка prompt/completion;
 *  spent_time_ms  — длительность вызова задачи, мс;
 *  status         — success/error/timeout.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('llm_usages', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 64);
            $table->string('model', 128);
            $table->string('task', 255);
            $table->string('object', 128)->nullable();
            $table->string('object_id', 64)->nullable();

            $table->unsignedBigInteger('spent_tokens')->default(0);
            $table->unsignedInteger('prompt_tokens')->default(0);
            $table->unsignedInteger('completion_tokens')->default(0);
            $table->unsignedInteger('spent_time_ms')->default(0);

            $table->timestampTz('started_at');
            $table->timestampTz('ended_at');
            $table->string('status', 16);
            $table->text('error')->nullable();
            $table->jsonb('meta')->nullable();

            $table->index(['provider', 'model', 'started_at'], 'llm_usages_provider_model_started_idx');
            $table->index(['task', 'started_at'], 'llm_usages_task_started_idx');
            $table->index(['object', 'object_id'], 'llm_usages_object_idx');
            $table->index('started_at', 'llm_usages_started_idx');
            $table->index(['status', 'started_at'], 'llm_usages_status_started_idx');
        });

        DB::statement(
            "ALTER TABLE llm_usages
             ADD CONSTRAINT llm_usages_status_check
             CHECK (status IN ('success', 'error', 'timeout'))"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('llm_usages');
    }
};
