<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Уроки одного учебного дня внутри недели цикла (индивидуальная сетка дня).
 *
 * Используется как переопределение недельной сетки для конкретного дня
 * недели: начало первого урока и последовательность уроков с перерывами.
 */
final readonly class LessonDay
{
    /**
     * @param list<LessonPeriod> $lessons
     */
    public function __construct(
        public int $startMinute,
        public array $lessons,
    ) {
        if ($startMinute < 0 || $startMinute >= 1440) {
            throw new InvalidScheduleConstraint('lesson day start_time must be within a day');
        }
        if ($lessons === []) {
            throw new InvalidScheduleConstraint('lesson day must contain at least one lesson');
        }
        foreach ($lessons as $lesson) {
            if (!$lesson instanceof LessonPeriod) {
                throw new InvalidScheduleConstraint('Lesson day entry must be a LessonPeriod');
            }
        }

        $cursor = $startMinute;
        foreach ($lessons as $lesson) {
            $cursor += $lesson->duration + $lesson->breakAfter;
        }
        if ($cursor > 1440) {
            throw new InvalidScheduleConstraint('lesson day must fit within one day');
        }
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        TimeWindow::assertKnownKeys($data, ['start_time', 'start', 'lessons']);

        $startValue = $data['start_time'] ?? $data['start'] ?? null;
        if (!is_string($startValue)
            || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $startValue)
        ) {
            throw new InvalidScheduleConstraint('lesson day start_time must be HH:MM');
        }

        [$hours, $minutes] = array_map('intval', explode(':', $startValue));
        $startMinute = $hours * 60 + $minutes;

        $lessonsData = $data['lessons'] ?? null;
        if (!is_array($lessonsData) || $lessonsData === []) {
            throw new InvalidScheduleConstraint('lesson day lessons must be a non-empty array');
        }

        return new self(
            $startMinute,
            array_map(static function (mixed $lesson): LessonPeriod {
                if (!is_array($lesson)) {
                    throw new InvalidScheduleConstraint('Lesson day entry must be an object');
                }

                return LessonPeriod::fromArray($lesson);
            }, array_values($lessonsData)),
        );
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
        return [
            'start_time' => sprintf('%02d:%02d', intdiv($this->startMinute, 60), $this->startMinute % 60),
            'lessons' => array_map(
                static fn (LessonPeriod $lesson): array => $lesson->toArray(),
                $this->lessons,
            ),
        ];
    }
}
