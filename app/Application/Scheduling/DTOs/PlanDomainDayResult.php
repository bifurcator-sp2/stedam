<?php

declare(strict_types=1);

namespace App\Application\Scheduling\DTOs;

/**
 * Результат дневного планирования одного домена (§2.5.4).
 */
final readonly class PlanDomainDayResult
{
    public function __construct(
        public int $daysProcessed,
    ) {}
}
