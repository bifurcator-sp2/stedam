<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Провайдер городов для страны (docs/city-resolution-api-spec.md §2.1).
 *
 * Значение — ключ из config/geo.php -> providers. Пустое значение означает
 * провайдера по умолчанию (geo.default_provider).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('countries', function (Blueprint $table) {
            $table->string('city_provider', 32)->nullable()->after('phone_code');
        });

        // Существующие страны: РФ — ФИАС, остальные — глобальный GeoNames.
        DB::table('countries')
            ->where('iso2', 'RU')
            ->update(['city_provider' => 'fias']);

        DB::table('countries')
            ->whereNull('city_provider')
            ->update(['city_provider' => 'geonames']);
    }

    public function down(): void
    {
        Schema::table('countries', function (Blueprint $table) {
            $table->dropColumn('city_provider');
        });
    }
};
