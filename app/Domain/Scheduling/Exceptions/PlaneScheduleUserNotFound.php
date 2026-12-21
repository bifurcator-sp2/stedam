<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\Exceptions;

use DomainException;

final class PlaneScheduleUserNotFound extends DomainException
{
    public static function withId(int $id): self
    {
        return new self("Plane schedule user {$id} not found");
    }
}
