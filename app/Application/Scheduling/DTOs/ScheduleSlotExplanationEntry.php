<?php

declare(strict_types=1);

namespace App\Application\Scheduling\DTOs;

/**
 * Объяснение одного урока в конкретном слоте.
 */
final readonly class ScheduleSlotExplanationEntry
{
    /**
     * @param array{summary: string, steps: list<string>, algorithm: array<string, mixed>} $explanation
     */
    public function __construct(
        public ScheduleSandboxEntry $entry,
        public array $explanation,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->entry->toArray() + [
            'explanation' => $this->explanation,
        ];
    }
}
