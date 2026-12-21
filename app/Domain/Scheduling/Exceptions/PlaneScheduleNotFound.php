<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\Exceptions;

use DomainException;

final class PlaneScheduleNotFound extends DomainException
{
    public static function withId(int $id): self
    {
        return new self("Plane schedule {$id} not found");
    }
}
