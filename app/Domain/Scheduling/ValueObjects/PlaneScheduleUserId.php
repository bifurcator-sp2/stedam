<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleId;

final readonly class PlaneScheduleUserId
{
    public function __construct(public int $value)
    {
        if ($value <= 0) {
            throw new InvalidScheduleId('PlaneScheduleUserId must be a positive integer');
        }
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
