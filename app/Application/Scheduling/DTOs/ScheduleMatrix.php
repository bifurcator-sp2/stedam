<?php

declare(strict_types=1);

namespace App\Application\Scheduling\DTOs;

use App\Domain\Scheduling\ValueObjects\LocalDate;

/**
 * Read-model «домены × слоты» (docs/scheduler.md §2.5.2, §2.6, S8).
 *
 * Не источник истины: строится по планам, правилам и календарю.
 */
final readonly class ScheduleMatrix
{
    /**
     * @param list<ScheduleMatrixDomain> $domains
     */
    public function __construct(
        public LocalDate $dateFrom,
        public LocalDate $dateTo,
        public array $domains,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'date_from' => $this->dateFrom->value,
            'date_to' => $this->dateTo->value,
            'domains' => array_map(
                static fn (ScheduleMatrixDomain $domain): array => $domain->toArray(),
                $this->domains,
            ),
        ];
    }
}
