<?php

declare(strict_types=1);

namespace App\Application\Scheduling\DTOs;

use App\Domain\Scheduling\ValueObjects\LocalDate;

/**
 * Локальный день песочницы: занятые и свободные слоты.
 */
final readonly class ScheduleSandboxDay
{
    /**
     * @param list<ScheduleSandboxSlot> $slots
     */
    public function __construct(
        public LocalDate $date,
        public array $slots,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'date' => $this->date->value,
            'slots' => array_map(
                static fn (ScheduleSandboxSlot $slot): array => $slot->toArray(),
                $this->slots,
            ),
        ];
    }
}
