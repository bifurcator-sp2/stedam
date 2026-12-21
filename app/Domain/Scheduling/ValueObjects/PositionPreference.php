<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Мягкое предпочтение положения агрегата в дне/неделе
 * (plane_schedules.rules, docs/scheduler.md §2.4.3).
 */
final readonly class PositionPreference
{
    public function __construct(
        public float $value,
        public float $weight = 1.0,
    ) {
        if (!is_finite($value) || $value < 0.0 || $value > 1.0) {
            throw new InvalidScheduleConstraint('Position value must be between 0 and 1');
        }
        if (!is_finite($weight) || $weight < 0.0) {
            throw new InvalidScheduleConstraint('Position weight must be >= 0');
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        TimeWindow::assertKnownKeys($data, ['value', 'weight']);

        if (!array_key_exists('value', $data) || !self::isNumber($data['value'])) {
            throw new InvalidScheduleConstraint('Position preference requires numeric "value"');
        }

        $weight = 1.0;
        if (array_key_exists('weight', $data)) {
            if (!self::isNumber($data['weight'])) {
                throw new InvalidScheduleConstraint('Position weight must be numeric');
            }
            $weight = (float) $data['weight'];
        }

        return new self((float) $data['value'], $weight);
    }

    /**
     * @return array{value: float, weight: float}
     */
    public function toArray(): array
    {
        return [
            'value' => $this->value,
            'weight' => $this->weight,
        ];
    }

    private static function isNumber(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && !is_bool($value);
    }
}
