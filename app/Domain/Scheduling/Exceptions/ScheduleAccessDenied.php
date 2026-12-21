<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\Exceptions;

use RuntimeException;

/**
 * Нет прав на операцию с учебным планом/доменом (docs/scheduler.md §2.3.2,
 * §2.6, §2.8).
 */
final class ScheduleAccessDenied extends RuntimeException
{
    public static function forDomain(int $domainId): self
    {
        return new self("Access to learn domain {$domainId} denied");
    }

    public static function forPlan(int $planId): self
    {
        return new self("Access to plane schedule {$planId} denied");
    }

    public static function forAction(string $action): self
    {
        return new self("Access denied for action: {$action}");
    }
}
