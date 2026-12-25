<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Доменные структурные ограничения расписания:
 *  - максимум уроков подряд в день;
 *  - максимум свободных слотов между занятиями (окон) в день/неделю;
 *  - предел суммарного веса на отрезок последовательных уроков.
 *
 * Значение 0 или отсутствие поля означает отсутствие ограничения.
 */
final readonly class SchedulingConstraints
{
    private function __construct(
        private int $maxConsecutiveLessons,
        private int $maxWindowsPerDay,
        private int $maxWindowsPerWeek,
        private ?SequenceWeightLimit $sequence,
    ) {}

    public static function none(): self
    {
        return new self(0, 0, 0, null);
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        TimeWindow::assertKnownKeys($data, [
            'max_consecutive_lessons',
            'max_windows_per_day',
            'max_windows_per_week',
            'sequence',
        ]);

        $maxConsecutive = self::nonNegativeInt($data, 'max_consecutive_lessons');
        $maxWindowsPerDay = self::nonNegativeInt($data, 'max_windows_per_day');
        $maxWindowsPerWeek = self::nonNegativeInt($data, 'max_windows_per_week');

        $sequence = null;
        if (array_key_exists('sequence', $data)) {
            if (!is_array($data['sequence'])) {
                throw new InvalidScheduleConstraint('constraints.sequence must be an object');
            }
            $sequence = SequenceWeightLimit::fromArray($data['sequence']);
        }

        return new self($maxConsecutive, $maxWindowsPerDay, $maxWindowsPerWeek, $sequence);
    }

    public function isEmpty(): bool
    {
        return $this->maxConsecutiveLessons === 0
            && $this->maxWindowsPerDay === 0
            && $this->maxWindowsPerWeek === 0
            && $this->sequence === null;
    }

    public function maxConsecutiveLessons(): int
    {
        return $this->maxConsecutiveLessons;
    }

    public function maxWindowsPerDay(): int
    {
        return $this->maxWindowsPerDay;
    }

    public function maxWindowsPerWeek(): int
    {
        return $this->maxWindowsPerWeek;
    }

    public function sequence(): ?SequenceWeightLimit
    {
        return $this->sequence;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $result = [];
        if ($this->maxConsecutiveLessons > 0) {
            $result['max_consecutive_lessons'] = $this->maxConsecutiveLessons;
        }
        if ($this->maxWindowsPerDay > 0) {
            $result['max_windows_per_day'] = $this->maxWindowsPerDay;
        }
        if ($this->maxWindowsPerWeek > 0) {
            $result['max_windows_per_week'] = $this->maxWindowsPerWeek;
        }
        if ($this->sequence !== null) {
            $result['sequence'] = $this->sequence->toArray();
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function nonNegativeInt(array $data, string $key): int
    {
        if (!array_key_exists($key, $data)) {
            return 0;
        }

        $value = $data[$key];
        if (!is_int($value) || $value < 0) {
            throw new InvalidScheduleConstraint("constraints.{$key} must be a non-negative integer");
        }

        return $value;
    }
}
