<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Признак платформенного курса.
 *
 * Платформенный курс ученик может самостоятельно добавить в расписание
 * личного домена. Метку ставят/снимают только admin и пользователи с ролью
 * platform (проверка — в Application-слое курсов).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->boolean('platform')->default(false)->index();
        });
    }

    public function down(): void
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->dropColumn('platform');
        });
    }
};
