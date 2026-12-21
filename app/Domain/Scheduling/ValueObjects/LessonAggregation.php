<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Агрегация уроков плана в блоки (plane_schedules.rules.aggregation,
 * docs/scheduler.md §2.4.3).
 *
 * size — сколько уроков идут подряд одним блоком; последний блок курса может
 * быть неполным. min_days_between — сколько календарных дней (включая выходные
 * и праздники) минимум между блоками; при заданном weeklyRhythm не применяется.
 * min_lessons_between — сколько часовых слотов между блоками в пределах одного
 * дня.
 */
final readonly class LessonAggregation
{
    public function __construct(
        public int $size = 1,
        public int $minDaysBetween = 0,
        public int $minLessonsBetween = 0,
    ) {
        if ($size < 1) {
            throw new InvalidScheduleConstraint('aggregation.size must be a positive integer');
        }
        if ($minDaysBetween < 0) {
            throw new InvalidScheduleConstraint('aggregation.min_days_between must be >= 0');
        }
        if ($minLessonsBetween < 0) {
            throw new InvalidScheduleConstraint('aggregation.min_lessons_between must be >= 0');
        }
    }

    public static function default(): self
    {
        return new self();
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        TimeWindow::assertKnownKeys($data, ['size', 'min_days_between', 'min_lessons_between']);

        $size = $data['size'] ?? 1;
        $minDays = $data['min_days_between'] ?? 0;
        $minLessons = $data['min_lessons_between'] ?? 0;

        if (!is_int($size)) {
            throw new InvalidScheduleConstraint('aggregation.size must be an integer');
        }
        if (!is_int($minDays)) {
            throw new InvalidScheduleConstraint('aggregation.min_days_between must be an integer');
        }
        if (!is_int($minLessons)) {
            throw new InvalidScheduleConstraint('aggregation.min_lessons_between must be an integer');
        }

        return new self($size, $minDays, $minLessons);
    }

    public function isDefault(): bool
    {
        return $this->size === 1
            && $this->minDaysBetween === 0
            && $this->minLessonsBetween === 0;
    }

    /**
     * @return array{size: int, min_days_between: int, min_lessons_between: int}
     */
    public function toArray(): array
    {
        return [
            'size' => $this->size,
            'min_days_between' => $this->minDaysBetween,
            'min_lessons_between' => $this->minLessonsBetween,
        ];
    }
}
