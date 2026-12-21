<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Недельная ритмичность начала агрегатов (docs/scheduler.md §2.4.3).
 *
 * Объект вида {"MO": [3], "TU": [2]}: номер дня недели => допустимые
 * 1-based номера уроков дня, с которых может начинаться агрегат.
 * Если ритмичность задана, автоматические агрегаты могут начинаться только
 * в этих позициях; дополнительная недельная ёмкость не заполняется.
 */
final readonly class WeeklyRhythm
{
    /**
     * @param array<string, list<int>> $startsByWeekday
     */
    private function __construct(private array $startsByWeekday) {}

    public static function empty(): self
    {
        return new self([]);
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        /** @var array<string, list<int>> $normalized */
        $normalized = [];

        foreach ($data as $weekdayCode => $lessonNumbers) {
            if (!is_string($weekdayCode)) {
                throw new InvalidScheduleConstraint(
                    'weeklyRhythm keys must be weekday codes'
                );
            }

            $weekday = Weekday::tryFrom($weekdayCode)
                ?? throw new InvalidScheduleConstraint(
                    "Unknown weeklyRhythm weekday code: {$weekdayCode}"
                );

            if (!is_array($lessonNumbers)) {
                throw new InvalidScheduleConstraint(
                    "weeklyRhythm.{$weekdayCode} must be an array of lesson numbers"
                );
            }

            $numbers = [];

            foreach ($lessonNumbers as $lessonNumber) {
                if (!is_int($lessonNumber) || $lessonNumber < 1) {
                    throw new InvalidScheduleConstraint(
                        "weeklyRhythm.{$weekdayCode} lesson numbers must be positive integers"
                    );
                }

                if (in_array($lessonNumber, $numbers, true)) {
                    throw new InvalidScheduleConstraint(
                        "Duplicate weeklyRhythm start {$weekdayCode}:{$lessonNumber}"
                    );
                }

                $numbers[] = $lessonNumber;
            }

            if ($numbers === []) {
                continue;
            }

            sort($numbers, SORT_NUMERIC);
            $normalized[$weekday->value] = $numbers;
        }

        $ordered = [];
        foreach (Weekday::cases() as $weekday) {
            if (isset($normalized[$weekday->value])) {
                $ordered[$weekday->value] = $normalized[$weekday->value];
            }
        }

        return new self($ordered);
    }

    public function isEmpty(): bool
    {
        return $this->startsByWeekday === [];
    }

    public function allows(Weekday $weekday, int $lessonNumber): bool
    {
        return in_array(
            $lessonNumber,
            $this->startsByWeekday[$weekday->value] ?? [],
            true,
        );
    }

    /**
     * @return list<int>
     */
    public function startsFor(Weekday $weekday): array
    {
        return $this->startsByWeekday[$weekday->value] ?? [];
    }

    /**
     * @return array<string, list<int>>
     */
    public function toArray(): array
    {
        return $this->startsByWeekday;
    }
}
