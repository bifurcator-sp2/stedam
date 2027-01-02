<?php

declare(strict_types=1);

namespace App\Application\AI\DTO;

use App\Enums\LlmUsageStatus;
use DateTimeInterface;

/**
 * Строка реестра трат: один вызов задачи, использовавшей модель.
 */
final readonly class LlmUsageRecord
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public string $provider,
        public string $model,
        public string $task,
        public int $spentTokens,
        public int $promptTokens,
        public int $completionTokens,
        public int $spentTimeMs,
        public DateTimeInterface $startedAt,
        public DateTimeInterface $endedAt,
        public LlmUsageStatus $status,
        public ?string $object = null,
        public ?string $objectId = null,
        public ?string $error = null,
        public array $meta = [],
        public ?float $inputCostUsd = null,
        public ?float $outputCostUsd = null,
        public ?float $totalCostUsd = null,
        public ?float $inputPriceUsdPerMillion = null,
        public ?float $outputPriceUsdPerMillion = null,
    ) {}
}
