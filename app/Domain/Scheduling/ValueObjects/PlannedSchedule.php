<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use DateTimeImmutable;

/**
 * Результат CoursePlanner: упорядоченные вхождения уроков и date_to плана.
 */
final readonly class PlannedSchedule
{
    /**
     * @param list<PlannedLesson> $occurrences
     * @param list<string> $comments пояснения к неочевидным решениям планировщика
     */
    public function __construct(
        private array $occurrences,
        private DateTimeImmutable $dateTo,
        private array $comments = [],
    ) {
        if ($occurrences === []) {
            throw new InvalidScheduleConstraint('Planned schedule must contain at least one lesson');
        }
    }

    /**
     * @return list<PlannedLesson>
     */
    public function occurrences(): array
    {
        return $this->occurrences;
    }

    /**
     * Конец последнего запланированного урока (полуоткрытый интервал плана
     * [date_from, date_to), docs/scheduler.md §2.3.2).
     */
    public function dateTo(): DateTimeImmutable
    {
        return $this->dateTo;
    }

    /**
     * @return list<string>
     */
    public function comments(): array
    {
        return $this->comments;
    }
}
