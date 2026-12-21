<?php

declare(strict_types=1);

namespace App\Domain\LearningDomains\Exceptions;

use DomainException;

final class DomainTypeUnavailable extends DomainException
{
    public static function forType(string $type): self
    {
        return new self("Learn domain type {$type} is not available yet");
    }
}
