<?php

declare(strict_types=1);

namespace App\Application\Scheduling\DTOs;

use App\Domain\Scheduling\ValueObjects\LocalDate;

/**
 * Один локальный день строки домена в матрице расписания.
 */
final readonly class ScheduleMatrixDay
{
    /**
     * @param list<ScheduleMatrixSlot> $slots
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
                static fn (ScheduleMatrixSlot $slot): array => $slot->toArray(),
                $this->slots,
            ),
        ];
    }
}
