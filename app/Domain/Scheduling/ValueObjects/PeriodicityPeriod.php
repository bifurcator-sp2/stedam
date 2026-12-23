<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

/**
 * Единица периодичности расписания домена (learn_domains.rules.periodical.period,
 * docs/scheduler.md §2.4.2).
 */
enum PeriodicityPeriod: string
{
    case Week = 'week';
    case Month = 'month';
    case Year = 'year';
}
