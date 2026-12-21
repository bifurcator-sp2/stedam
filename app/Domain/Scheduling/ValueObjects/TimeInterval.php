<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use DateTimeImmutable;

/**
 * Полуоткрытый интервал [start, end) в абсолютном времени (UTC-моменты).
 */
final readonly class TimeInterval
{
    public function __construct(
        public DateTimeImmutable $start,
        public DateTimeImmutable $end,
    ) {
        if ($end->getTimestamp() <= $start->getTimestamp()) {
            throw new InvalidScheduleConstraint('Time interval end must be after start');
        }
    }

    public function overlaps(self $other): bool
    {
        return $this->start->getTimestamp() < $other->end->getTimestamp()
            && $other->start->getTimestamp() < $this->end->getTimestamp();
    }

    public function minutes(): int
    {
        return (int) round(($this->end->getTimestamp() - $this->start->getTimestamp()) / 60);
    }

    public function clippedTo(DateTimeImmutable $start, DateTimeImmutable $end): ?self
    {
        if ($end->getTimestamp() <= $start->getTimestamp()) {
            return null;
        }

        $clippedStart = $this->start->getTimestamp() >= $start->getTimestamp() ? $this->start : $start;
        $clippedEnd = $this->end->getTimestamp() <= $end->getTimestamp() ? $this->end : $end;

        if ($clippedEnd->getTimestamp() <= $clippedStart->getTimestamp()) {
            return null;
        }

        return new self($clippedStart, $clippedEnd);
    }

    public function equals(self $other): bool
    {
        return $this->start->getTimestamp() === $other->start->getTimestamp()
            && $this->end->getTimestamp() === $other->end->getTimestamp();
    }
}
