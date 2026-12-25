<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Предел суммарного веса на отрезок из последовательных уроков.
 *
 * Отрезок — подряд идущие занятия в пределах одного дня (без свободных
 * слотов между ними); проверяется каждое скользящее окно указанного размера.
 */
final readonly class SequenceWeightLimit
{
    public function __construct(
        public int $size,
        public float $maxWeight,
    ) {
        if ($size < 2 || $size > 4) {
            throw new InvalidScheduleConstraint('sequence.size must be between 2 and 4');
        }
        if (!is_finite($maxWeight) || $maxWeight <= 0.0) {
            throw new InvalidScheduleConstraint('sequence.max_weight must be greater than 0');
        }
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        TimeWindow::assertKnownKeys($data, ['enabled', 'size', 'max_weight']);

        $enabled = $data['enabled'] ?? true;
        if (!is_bool($enabled)) {
            throw new InvalidScheduleConstraint('sequence.enabled must be a boolean');
        }
        if (!$enabled) {
            return null;
        }

        $size = $data['size'] ?? null;
        if (!is_int($size)) {
            throw new InvalidScheduleConstraint('sequence.size must be an integer');
        }

        $maxWeight = $data['max_weight'] ?? null;
        if (!is_int($maxWeight) && !is_float($maxWeight)) {
            throw new InvalidScheduleConstraint('sequence.max_weight must be a number');
        }

        return new self($size, (float) $maxWeight);
    }

    /**
     * @return array{enabled: true, size: int, max_weight: float}
     */
    public function toArray(): array
    {
        return [
            'enabled' => true,
            'size' => $this->size,
            'max_weight' => $this->maxWeight,
        ];
    }
}
