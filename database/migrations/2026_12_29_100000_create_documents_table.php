<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documents', function (Blueprint $table) {
            $table->id();

            // -1 — корень дерева. Формат совпадает с другими деревьями проекта.
            $table->integer('parent_id')->default(-1);
            $table->string('slug')->unique();
            $table->integer('order')->default(0);

            $table->timestampsTz();
            $table->softDeletesTz();

            $table->index('parent_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documents');
    }
};
