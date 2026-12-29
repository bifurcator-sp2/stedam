<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\Exceptions;

use DomainException;

/**
 * Нарушение инвариантов учебного плана/планирования (docs/scheduler.md §2.3.2,
 * §2.5).
 */
final class InvalidPlan extends DomainException
{
    public static function emptyCourse(int $courseId): self
    {
        return new self("Course {$courseId} has no lessons to schedule");
    }

    public static function nonPositiveDuration(): self
    {
        return new self('Plan duration must be positive');
    }

    public static function invalidDateRange(): self
    {
        return new self('Plan date_to must be greater than date_from');
    }

    public static function durationTooShort(int $lessons, int $durationHours): self
    {
        return new self(
            "Plan duration {$durationHours}h is shorter than the course length {$lessons}h"
        );
    }

    public static function planningHorizonExceeded(int $days): self
    {
        return new self("Could not place all lessons within {$days} days");
    }

    public static function courseNotPlannable(int $courseId): self
    {
        return new self("Course {$courseId} is not published or does not exist");
    }

    public static function startDateInPast(): self
    {
        return new self('Start date of a platform course plan cannot be before today');
    }

    public static function overlappingSameObject(int $domainId, string $object, int $objectId): self
    {
        return new self(
            "Plans for {$object} {$objectId} overlap in learn domain {$domainId}"
        );
    }

    public static function unsupportedObject(string $object): self
    {
        return new self("Plan object '{$object}' is not supported in MVP");
    }

    public static function planNotFound(int $planId): self
    {
        return new self("Plane schedule {$planId} not found");
    }

    public static function startedLearnsExist(int $planId): self
    {
        return new self("Plane schedule {$planId} has started learns and cannot be shifted");
    }

    public static function lessonNotPublished(int $lessonId): self
    {
        return new self("Lesson {$lessonId} is not published");
    }
}
