<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Расписание уроков домена по неделям цикла (docs/scheduler.md §2.4.2).
 *
 * Одна неделя применяется ко всем неделям цикла. Если недель несколько,
 * они задают n-недельную цикличность расписания (PeriodicalRules приводится
 * к period=week, periodLength=n).
 */
final readonly class LessonSchedule
{
    /**
     * @param list<LessonWeek> $weeks
     * @param list<Weekday>|null $weekdays
     */
    public function __construct(
        public array $weeks,
        public ?array $weekdays = null,
    ) {
        if ($weeks === []) {
            throw new InvalidScheduleConstraint('lesson schedule weeks must be a non-empty array');
        }
        foreach ($weeks as $week) {
            if (!$week instanceof LessonWeek) {
                throw new InvalidScheduleConstraint('Lesson schedule week must be a LessonWeek');
            }
        }
        if ($weekdays !== null) {
            if ($weekdays === []) {
                throw new InvalidScheduleConstraint('lesson schedule weekdays must be non-empty');
            }
            $seen = [];
            foreach ($weekdays as $weekday) {
                if (!$weekday instanceof Weekday) {
                    throw new InvalidScheduleConstraint('lesson schedule weekday must be a Weekday');
                }
                if (isset($seen[$weekday->value])) {
                    throw new InvalidScheduleConstraint("Duplicate lesson schedule weekday {$weekday->value}");
                }
                $seen[$weekday->value] = true;
            }
        }
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        TimeWindow::assertKnownKeys($data, ['weekdays', 'weeks', 'start_time', 'start', 'lessons']);

        $weekdays = null;
        if (array_key_exists('weekdays', $data)) {
            if (!is_array($data['weekdays'])) {
                throw new InvalidScheduleConstraint('lesson schedule weekdays must be an array');
            }
            $weekdays = [];
            foreach ($data['weekdays'] as $value) {
                if (!is_string($value)) {
                    throw new InvalidScheduleConstraint('lesson schedule weekday must be a string');
                }
                $weekdays[] = Weekday::tryFrom($value)
                    ?? throw new InvalidScheduleConstraint("Unknown lesson schedule weekday: {$value}");
            }
        }

        if (array_key_exists('weeks', $data)) {
            if (!is_array($data['weeks']) || $data['weeks'] === []) {
                throw new InvalidScheduleConstraint('lesson schedule weeks must be a non-empty array');
            }
            $weeksData = array_values($data['weeks']);
        } else {
            $weeksData = [array_intersect_key(
                $data,
                array_flip(['start_time', 'start', 'lessons']),
            )];
        }

        return new self(
            array_map(static function (mixed $week): LessonWeek {
                if (!is_array($week)) {
                    throw new InvalidScheduleConstraint('Lesson schedule week must be an object');
                }

                return LessonWeek::fromArray($week);
            }, $weeksData),
            $weekdays,
        );
    }

    /**
     * @return list<TimeWindow>
     */
    public function slotsFor(Weekday $weekday, int $weekIndex): array
    {
        $allowed = [];
        foreach ($this->weekdays ?? [
            Weekday::Monday,
            Weekday::Tuesday,
            Weekday::Wednesday,
            Weekday::Thursday,
            Weekday::Friday,
        ] as $day) {
            $allowed[$day->value] = $day;
        }

        // Индивидуальная сетка дня сама делает день учебным, даже если его
        // нет в общем списке weekdays.
        foreach ($this->weeks as $week) {
            foreach ($week->overriddenWeekdays() as $code) {
                $day = Weekday::tryFrom($code);
                if ($day !== null) {
                    $allowed[$day->value] = $day;
                }
            }
        }

        if (!isset($allowed[$weekday->value])) {
            return [];
        }

        $count = count($this->weeks);
        $index = (($weekIndex % $count) + $count) % $count;

        return $this->weeks[$index]->slotsFor($weekday);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $result = [];
        if ($this->weekdays !== null) {
            $result['weekdays'] = array_map(
                static fn (Weekday $weekday): string => $weekday->value,
                $this->weekdays,
            );
        }
        $result['weeks'] = array_map(
            static fn (LessonWeek $week): array => $week->toArray(),
            $this->weeks,
        );

        return $result;
    }
}
