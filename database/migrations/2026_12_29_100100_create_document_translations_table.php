<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_translations', function (Blueprint $table) {
            $table->id();

            $table->foreignId('document_id')
                ->constrained('documents')
                ->cascadeOnDelete();

            $table->string('locale', 8);
            $table->string('title');
            $table->text('description')->nullable();
            $table->longText('htmltext')->nullable();

            $table->timestampsTz();

            $table->unique(
                ['document_id', 'locale'],
                'document_translations_unique'
            );
            $table->index('locale');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_translations');
    }
};
