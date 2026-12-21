<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Enums\ScheduleConflictResource;

/**
 * Предупреждение о пересечении занятости (docs/scheduler.md §2.5.5).
 *
 * Не является жёстким ограничением: планировщик/create learns его не
 * отменяют. История предупреждений не хранится — считается по запросу.
 */
final readonly class ScheduleConflict
{
    public function __construct(
        public ScheduleConflictResource $resource,
        public int $resourceId,
        public ScheduleOccurrence $first,
        public ScheduleOccurrence $second,
        public TimeInterval $overlap,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'resource' => $this->resource->value,
            'resource_id' => $this->resourceId,
            'first' => [
                'plane_schedule_id' => $this->first->planeScheduleId,
                'learn_domain_id' => $this->first->learnDomainId,
                'lesson_id' => $this->first->lessonId,
                'start' => $this->first->interval->start->format(DATE_ATOM),
                'end' => $this->first->interval->end->format(DATE_ATOM),
            ],
            'second' => [
                'plane_schedule_id' => $this->second->planeScheduleId,
                'learn_domain_id' => $this->second->learnDomainId,
                'lesson_id' => $this->second->lessonId,
                'start' => $this->second->interval->start->format(DATE_ATOM),
                'end' => $this->second->interval->end->format(DATE_ATOM),
            ],
            'overlap' => [
                'start' => $this->overlap->start->format(DATE_ATOM),
                'end' => $this->overlap->end->format(DATE_ATOM),
            ],
        ];
    }
}
