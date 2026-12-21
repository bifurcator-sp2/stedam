<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\Exceptions;

use DomainException;

/**
 * В указанном слоте расписания нет урока для объяснения.
 */
final class ScheduleSlotNotFound extends DomainException
{
    public static function forSlot(string $date, string $startLocal): self
    {
        return new self("Schedule slot {$date} {$startLocal} has no scheduled lesson");
    }
}
