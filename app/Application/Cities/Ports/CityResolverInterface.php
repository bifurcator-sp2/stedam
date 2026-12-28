<?php

declare(strict_types=1);

namespace App\Application\Cities\Ports;

use App\Application\Cities\DTOs\CityData;

/**
 * Провайдер городов страны (docs/city-resolution-api-spec.md §4).
 */
interface CityResolverInterface
{
    /** Ключ провайдера из config/geo.php (он же source в CityData). */
    public function provider(): string;

    /** Настроен ли провайдер (ключ API, username и т. п.). */
    public function isConfigured(): bool;

    /**
     * Поиск городов страны по строке.
     *
     * @return list<CityData>
     */
    public function search(string $query, string $countryCode, int $limit = 10): array;

    /**
     * Город по идентификатору провайдера (source_id).
     * null — город не найден или объект не является городом.
     */
    public function find(string $sourceId): ?CityData;
}
