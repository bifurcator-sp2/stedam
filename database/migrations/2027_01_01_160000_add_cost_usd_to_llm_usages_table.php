<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Стоимость LLM-вызовов в USD и снимок тарифа на момент вызова.
 *
 * Стоимость считается в ModelTaskRunner по тарифам из config/ai.php →
 * pricing и пишется вместе с токенами. Старые строки остаются NULL:
 * исторический тариф для них не восстановить.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('llm_usages', function (Blueprint $table) {
            $table->decimal('input_cost_usd', 18, 8)->nullable()->after('completion_tokens');
            $table->decimal('output_cost_usd', 18, 8)->nullable()->after('input_cost_usd');
            $table->decimal('cost_usd', 18, 8)->nullable()->after('output_cost_usd');
            $table->decimal('input_price_usd_per_million', 14, 6)->nullable()->after('cost_usd');
            $table->decimal('output_price_usd_per_million', 14, 6)->nullable()->after('input_price_usd_per_million');
        });
    }

    public function down(): void
    {
        Schema::table('llm_usages', function (Blueprint $table) {
            $table->dropColumn([
                'input_cost_usd',
                'output_cost_usd',
                'cost_usd',
                'input_price_usd_per_million',
                'output_price_usd_per_million',
            ]);
        });
    }
};
