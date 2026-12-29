<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Последний рассчитанный отчёт о пересечениях расписания пользователя.
 *
 * Хранится только на personal-домене: подробности содержат домен, курс,
 * урок и интервалы пересечения, чтобы фронт мог показать их в расписании
 * без повторного запуска расчёта.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('learn_domains', function (Blueprint $table) {
            $table->jsonb('conflicts')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('learn_domains', function (Blueprint $table) {
            $table->dropColumn('conflicts');
        });
    }
};
