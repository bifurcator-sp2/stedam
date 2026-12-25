<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Вес узла таксономии.
 *
 * Используется как вес урока, относящегося к этому узлу. Урок не хранит
 * собственный вес: значение берётся из непосредственно связанного узла.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('taxonomies', function (Blueprint $table) {
            $table->float('weight')->default(2.5);
        });
    }

    public function down(): void
    {
        Schema::table('taxonomies', function (Blueprint $table) {
            $table->dropColumn('weight');
        });
    }
};
