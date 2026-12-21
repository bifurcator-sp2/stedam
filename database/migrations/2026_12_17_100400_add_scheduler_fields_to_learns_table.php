<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Происхождение и домен прохождения (docs/scheduler.md §2.3.5, §2.7).
 *
 * Колонки nullable: старые learns и standalone-прохождения без плана не
 * имеют plane_schedule_id, а legacy-строки — learn_domain_id. Обязательность
 * для новых learns обеспечивает Application-слой (этап 4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('learns', function (Blueprint $table) {
            $table->foreignId('learn_domain_id')
                ->nullable()
                ->after('lesson_id')
                ->constrained('learn_domains')
                ->nullOnDelete();

            $table->foreignId('plane_schedule_id')
                ->nullable()
                ->after('learn_domain_id')
                ->constrained('plane_schedules')
                ->nullOnDelete();

            $table->index('learn_domain_id', 'learns_learn_domain_id_idx');
            $table->index('plane_schedule_id', 'learns_plane_schedule_id_idx');
        });
    }

    public function down(): void
    {
        Schema::table('learns', function (Blueprint $table) {
            $table->dropIndex('learns_learn_domain_id_idx');
            $table->dropIndex('learns_plane_schedule_id_idx');
            $table->dropConstrainedForeignId('plane_schedule_id');
            $table->dropConstrainedForeignId('learn_domain_id');
        });
    }
};
