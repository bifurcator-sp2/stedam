<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\Services;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\ValueObjects\TimeInterval;
use DateTimeImmutable;

/**
 * Интервалы ручных постановок уроков.
 *
 * Ручной урок — часовой интервал, начинающийся в заданный момент. Ручные
 * постановки разных планов не могут пересекаться (docs/scheduler.md §2.4.3).
 */
final class ManualScheduleIntervals
{
    public static function forStart(DateTimeImmutable $start): TimeInterval
    {
        return new TimeInterval(
            $start,
            $start->modify('+3600 seconds'),
        );
    }

    /**
     * @param list<TimeInterval> $intervals
     */
    public static function assertNoOverlaps(array $intervals): void
    {
        if ($intervals === []) {
            return;
        }

        usort(
            $intervals,
            static fn (TimeInterval $a, TimeInterval $b): int =>
                $a->start->getTimestamp() <=> $b->start->getTimestamp()
                ?: $a->end->getTimestamp() <=> $b->end->getTimestamp(),
        );

        $previousEnd = null;

        foreach ($intervals as $interval) {
            if ($previousEnd !== null
                && $interval->start->getTimestamp() < $previousEnd
            ) {
                throw new InvalidScheduleConstraint('Manual schedules must not overlap');
            }

            $previousEnd = $previousEnd === null
                ? $interval->end->getTimestamp()
                : max($previousEnd, $interval->end->getTimestamp());
        }
    }
}
