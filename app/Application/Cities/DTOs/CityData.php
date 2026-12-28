<?php

declare(strict_types=1);

namespace App\Application\Cities\DTOs;

/**
 * Город в универсальной схеме.
 *
 * Этот же объект сохраняется в user_data.city и возвращается API городов.
 * Контракт: docs/city-resolution-api-spec.md §2.
 */
final readonly class CityData
{
    public const STATUS_VERIFIED = 'verified';

    public const STATUS_UNVERIFIED = 'unverified';

    public const STATUS_MANUAL = 'manual';

    /**
     * @param  float|null  $lat  Широта (если провайдер её отдаёт)
     * @param  float|null  $lon  Долгота (если провайдер её отдаёт)
     * @param  string|null  $raw  Исходная строка поиска
     */
    public function __construct(
        public string $name,
        public ?string $region,
        public string $countryCode,
        public string $source,
        public ?string $sourceId,
        public ?string $sourceIdType,
        public ?float $lat,
        public ?float $lon,
        public string $status = self::STATUS_VERIFIED,
        public ?string $raw = null,
        public ?string $resolvedAt = null,
    ) {}

    /**
     * @return array{
     *     name: string,
     *     region: string|null,
     *     country_code: string,
     *     source: string,
     *     source_id: string|null,
     *     source_id_type: string|null,
     *     lat: float|null,
     *     lon: float|null,
     *     status: string,
     *     raw: string|null,
     *     resolved_at: string|null
     * }
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'region' => $this->region,
            'country_code' => $this->countryCode,
            'source' => $this->source,
            'source_id' => $this->sourceId,
            'source_id_type' => $this->sourceIdType,
            'lat' => $this->lat,
            'lon' => $this->lon,
            'status' => $this->status,
            'raw' => $this->raw,
            'resolved_at' => $this->resolvedAt,
        ];
    }
}
