<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * user_data.city: строка -> JSONB с единой схемой города
 * (docs/city-resolution-api-spec.md §2.2).
 *
 * Ранее сохранённые строки конвертируются в минимальный объект:
 * { name, source: user, status: unverified }. Код страны подставляется из
 * user_data.country_id, если он заполнен.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE user_data
            ALTER COLUMN city TYPE jsonb
            USING CASE
                WHEN city IS NULL OR btrim(city) = '' THEN NULL
                WHEN left(btrim(city), 1) IN ('{', '[') THEN btrim(city)::jsonb
                ELSE jsonb_build_object(
                    'name', city,
                    'country_code', NULL::text,
                    'source', 'user',
                    'source_id', NULL::text,
                    'source_id_type', 'manual',
                    'lat', NULL::double precision,
                    'lon', NULL::double precision,
                    'status', 'unverified',
                    'raw', city,
                    'resolved_at', NULL::text
                )
            END
        SQL);

        DB::statement(<<<'SQL'
            UPDATE user_data AS ud
            SET city = jsonb_set(ud.city, '{country_code}', to_jsonb(btrim(c.iso2)))
            FROM countries AS c
            WHERE c.id = ud.country_id
              AND ud.city IS NOT NULL
              AND (ud.city->>'country_code') IS NULL
        SQL);
    }

    public function down(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE user_data
            ALTER COLUMN city TYPE varchar(255)
            USING NULLIF(city->>'name', '')
        SQL);
    }
};
