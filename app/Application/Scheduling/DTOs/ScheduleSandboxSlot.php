<?php

declare(strict_types=1);

namespace App\Application\Scheduling\DTOs;

use DateTimeImmutable;

/**
 * Часовой слот песочницы.
 */
final readonly class ScheduleSandboxSlot
{
    /**
     * @param list<ScheduleSandboxEntry> $entries
     */
    public function __construct(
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
            'start_local' => $this->startLocal,
            'end_local' => $this->endLocal,
            'start' => $this->start->format(DATE_ATOM),
            'end' => $this->end->format(DATE_ATOM),
            'entries' => array_map(
                static fn (ScheduleSandboxEntry $entry): array => $entry->toArray(),
                $this->entries,
            ),
        ];
    }
}
