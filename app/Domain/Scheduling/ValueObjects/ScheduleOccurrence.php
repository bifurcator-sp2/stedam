<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Материализованное/расчётное вхождение урока плана в расписании
 * (docs/scheduler.md §2.5.5). Используется детектором пересечений и
 * read-моделью матрицы.
 */
final readonly class ScheduleOccurrence
{
    public function __construct(
        public int $planeScheduleId,
        public int $learnDomainId,
        public int $lessonId,
        public TimeInterval $interval,
    ) {
        if ($planeScheduleId <= 0) {
            throw new InvalidScheduleConstraint('Plane schedule id must be positive');
        }
        if ($learnDomainId <= 0) {
            throw new InvalidScheduleConstraint('Learn domain id must be positive');
        }
        if ($lessonId <= 0) {
            throw new InvalidScheduleConstraint('Lesson id must be positive');
        }
    }
}
