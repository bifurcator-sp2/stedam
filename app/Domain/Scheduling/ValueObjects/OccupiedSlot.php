<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Занятый слот домена: интервал и вес урока, его занимающего.
 */
final readonly class OccupiedSlot
{
    public function __construct(
        public TimeInterval $interval,
        public float $weight,
    ) {
        if (!is_finite($weight) || $weight < 0.0) {
            throw new InvalidScheduleConstraint(
                'Occupied slot weight must be a non-negative number'
            );
        }
    }
}
