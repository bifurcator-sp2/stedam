<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Город в профиле пользователя.
 *
 * Используется вместе с ФИО и страной в отображаемом названии группового
 * домена преподавателя (GET /api/learn-domains/my).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_data', function (Blueprint $table) {
            $table->string('city')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('user_data', function (Blueprint $table) {
            $table->dropColumn('city');
        });
    }
};
