<?php

declare(strict_types=1);

namespace App\Application\Scheduling\DTOs;

use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;

/**
 * Итог перепланирования одного плана (docs/scheduler.md §2.5.5).
 */
final readonly class RescheduledPlan
{
    public function __construct(
        public PlaneScheduleId $planeScheduleId,
        public bool $dateToChanged,
        public int $rescheduledLearns,
    ) {}

    public function changed(): bool
    {
        return $this->dateToChanged || $this->rescheduledLearns > 0;
    }
}
