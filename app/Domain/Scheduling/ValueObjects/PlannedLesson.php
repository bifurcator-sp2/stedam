<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Вхождение урока в рассчитанном расписании (не хранится в БД,
 * docs/scheduler.md §2.5.3).
 */
final readonly class PlannedLesson
{
    public function __construct(
        public int $lessonId,
        public TimeInterval $interval,
        public float $weight = LessonWeight::DEFAULT,
        public bool $manual = false,
    ) {
        if ($lessonId <= 0) {
            throw new InvalidScheduleConstraint('Lesson id must be positive');
        }
        if (!is_finite($weight) || $weight < 0.0) {
            throw new InvalidScheduleConstraint('Lesson weight must be a non-negative number');
        }
    }
}
