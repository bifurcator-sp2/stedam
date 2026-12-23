<?php

declare(strict_types=1);

namespace App\Application\Scheduling\DTOs;

use DateTimeImmutable;

/**
 * Слот (час) в матрице домена на конкретный локальный день.
 */
final readonly class ScheduleMatrixSlot
{
    /**
     * @param list<ScheduleMatrixEntry> $entries
     */
    public function __construct(
        public string $startLocal,
        public string $endLocal,
        public DateTimeImmutable $start,
        public DateTimeImmutable $end,
        public array $entries,
        public ?string $conflict = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $result = [
            'start_local' => $this->startLocal,
            'end_local' => $this->endLocal,
            'start' => $this->start->format(DATE_ATOM),
            'end' => $this->end->format(DATE_ATOM),
            'entries' => array_map(
                static fn (ScheduleMatrixEntry $entry): array => $entry->toArray(),
                $this->entries,
            ),
        ];

        if ($this->conflict !== null) {
            $result['conflict'] = $this->conflict;
        }

        return $result;
    }
}
