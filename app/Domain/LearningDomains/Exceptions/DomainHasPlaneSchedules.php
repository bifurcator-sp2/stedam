<?php

declare(strict_types=1);

namespace App\Domain\LearningDomains\Exceptions;

use DomainException;

final class DomainHasPlaneSchedules extends DomainException
{
    public static function forId(int $id): self
    {
        return new self("Learn domain {$id} has plane schedules and cannot be deleted");
    }
}
