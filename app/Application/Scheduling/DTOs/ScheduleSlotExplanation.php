<?php

declare(strict_types=1);

namespace App\Application\Scheduling\DTOs;

use App\Domain\Scheduling\ValueObjects\LocalDate;
use DateTimeImmutable;

/**
 * Ответ объяснения конкретного слота расписания.
 */
final readonly class ScheduleSlotExplanation
{
    /**
     * @param list<ScheduleSlotExplanationEntry> $entries
     */
    public function __construct(
        public int $learnDomainId,
        public string $timezone,
        public LocalDate $date,
        public string $startLocal,
        public string $endLocal,
        public DateTimeImmutable $start,
        public DateTimeImmutable $end,
        public array $entries,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'learn_domain_id' => $this->learnDomainId,
            'timezone' => $this->timezone,
            'slot' => [
                'date' => $this->date->value,
                'start_local' => $this->startLocal,
                'end_local' => $this->endLocal,
                'start' => $this->start->format(DATE_ATOM),
                'end' => $this->end->format(DATE_ATOM),
            ],
            'entries' => array_map(
                static fn (ScheduleSlotExplanationEntry $entry): array => $entry->toArray(),
                $this->entries,
            ),
        ];
    }
}
