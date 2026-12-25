<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Слот n-недельного штампа периодичного расписания.
 *
 * Координаты не зависят от конкретного цикла: week — 1-based номер недели
 * внутри цикла (periodLength недель), weekday — день недели, slot — 1-based
 * номер урока в дневной сетке этой недели (lesson_schedule weeks[].lessons
 * или weeks[].days[weekday].lessons).
 *
 * В JSON: {"week": 1, "weekday": "MO", "slot": 1}.
 */
final readonly class CycleSlot
{
    public function __construct(
        public int $week,
        public Weekday $weekday,
        public int $slot,
    ) {
        if ($week < 1) {
            throw new InvalidScheduleConstraint('cycle slot week must be a positive integer');
        }
        if ($slot < 1) {
            throw new InvalidScheduleConstraint('cycle slot slot must be a positive integer');
        }
    }

    public static function fromArray(mixed $data): self
    {
        if (! is_array($data)) {
            throw new InvalidScheduleConstraint('cycle slot must be an object');
        }

        TimeWindow::assertKnownKeys($data, ['week', 'weekday', 'slot']);

        $week = $data['week'] ?? null;
        if (! is_int($week) || $week < 1) {
            throw new InvalidScheduleConstraint('cycle slot week must be a positive integer');
        }

        $weekdayValue = $data['weekday'] ?? null;
        $weekday = is_string($weekdayValue) ? Weekday::tryFrom($weekdayValue) : null;
        if ($weekday === null) {
            throw new InvalidScheduleConstraint(
                'cycle slot weekday must be one of: '.implode(', ', Weekday::codes())
            );
        }

        $slot = $data['slot'] ?? null;
        if (! is_int($slot) || $slot < 1) {
            throw new InvalidScheduleConstraint('cycle slot slot must be a positive integer');
        }

        return new self($week, $weekday, $slot);
    }

    /**
     * @return array{week: int, weekday: string, slot: int}
     */
    public function toArray(): array
    {
        return [
            'week' => $this->week,
            'weekday' => $this->weekday->value,
            'slot' => $this->slot,
        ];
    }

    public function equals(self $other): bool
    {
        return $this->week === $other->week
            && $this->weekday === $other->weekday
            && $this->slot === $other->slot;
    }
}
