<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

/**
 * Свободные слоты одного домена на локальный день, рассчитанные
 * SchedulePlanner.
 */
final readonly class SlotsForDay
{
    /**
     * @param list<TimeInterval> $slots
     */
    public function __construct(
        private array $slots,
    ) {}

    /**
     * @return list<TimeInterval>
     */
    public function slots(): array
    {
        return $this->slots;
    }

    public function isEmpty(): bool
    {
        return $this->slots === [];
    }
}
