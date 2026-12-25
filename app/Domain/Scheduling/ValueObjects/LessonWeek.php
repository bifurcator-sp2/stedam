<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Расписание уроков на одну неделю: начало первого урока и список уроков.
 */
final readonly class LessonWeek
{
    /**
     * @param list<LessonPeriod> $lessons
     * @param array<string, LessonDay> $days индивидуальные сетки по дням недели
     */
    public function __construct(
        public int $startMinute,
        public array $lessons,
        public array $days = [],
    ) {
        if ($startMinute < 0 || $startMinute >= 1440) {
            throw new InvalidScheduleConstraint('lesson schedule start_time must be within a day');
        }
        if ($lessons === []) {
            throw new InvalidScheduleConstraint('lesson schedule must contain at least one lesson');
        }
        foreach ($lessons as $lesson) {
            if (!$lesson instanceof LessonPeriod) {
                throw new InvalidScheduleConstraint('Lesson schedule entry must be a LessonPeriod');
            }
        }

        foreach ($days as $weekdayCode => $day) {
            if (!is_string($weekdayCode) || Weekday::tryFrom($weekdayCode) === null) {
                throw new InvalidScheduleConstraint('lesson schedule days keys must be weekday codes');
            }
            if (!$day instanceof LessonDay) {
                throw new InvalidScheduleConstraint('Lesson schedule day must be a LessonDay');
            }
        }

        $cursor = $startMinute;
        foreach ($lessons as $lesson) {
            $cursor += $lesson->duration + $lesson->breakAfter;
        }
        if ($cursor > 1440) {
            throw new InvalidScheduleConstraint('lesson schedule must fit within one day');
        }
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        TimeWindow::assertKnownKeys($data, ['start_time', 'start', 'lessons', 'days']);

        $startValue = $data['start_time'] ?? $data['start'] ?? null;
        if (!is_string($startValue)
            || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $startValue)
        ) {
            throw new InvalidScheduleConstraint('lesson schedule start_time must be HH:MM');
        }

        [$hours, $minutes] = array_map('intval', explode(':', $startValue));
        $startMinute = $hours * 60 + $minutes;

        $lessonsData = $data['lessons'] ?? null;
        if (!is_array($lessonsData) || $lessonsData === []) {
            throw new InvalidScheduleConstraint('lesson schedule lessons must be a non-empty array');
        }

        $days = [];
        $daysData = $data['days'] ?? [];
        if (!is_array($daysData)) {
            throw new InvalidScheduleConstraint('lesson schedule days must be an object');
        }
        foreach ($daysData as $weekdayCode => $dayData) {
            $weekday = is_string($weekdayCode) ? Weekday::tryFrom($weekdayCode) : null;
            if ($weekday === null) {
                throw new InvalidScheduleConstraint("Unknown lesson schedule day: {$weekdayCode}");
            }
            if (!is_array($dayData)) {
                throw new InvalidScheduleConstraint('Lesson schedule day must be an object');
            }
            $days[$weekday->value] = LessonDay::fromArray($dayData);
        }

        return new self(
            $startMinute,
            array_map(static function (mixed $lesson): LessonPeriod {
                if (!is_array($lesson)) {
                    throw new InvalidScheduleConstraint('Lesson schedule entry must be an object');
                }

                return LessonPeriod::fromArray($lesson);
            }, array_values($lessonsData)),
            $days,
        );
    }

    /**
     * Слоты конкретного дня недели: индивидуальная сетка, если задана,
     * иначе общая недельная сетка.
     *
     * @return list<TimeWindow>
     */
    public function slotsFor(Weekday $weekday): array
    {
        return isset($this->days[$weekday->value])
            ? $this->days[$weekday->value]->slots()
            : $this->slots();
    }

    /**
     * @return list<string>
     */
    public function overriddenWeekdays(): array
    {
        return array_keys($this->days);
    }

    /**
     * @return list<TimeWindow>
     */
    public function slots(): array
    {
        $slots = [];
        $cursor = $this->startMinute;

        foreach ($this->lessons as $lesson) {
            $end = $cursor + $lesson->duration;
            $slots[] = new TimeWindow($cursor, $end);
            $cursor = $end + $lesson->breakAfter;
        }

        return $slots;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $result = [
            'start_time' => sprintf('%02d:%02d', intdiv($this->startMinute, 60), $this->startMinute % 60),
            'lessons' => array_map(
                static fn (LessonPeriod $lesson): array => $lesson->toArray(),
                $this->lessons,
            ),
        ];

        if ($this->days !== []) {
            $result['days'] = array_map(
                static fn (LessonDay $day): array => $day->toArray(),
                $this->days,
            );
        }

        return $result;
    }
}
