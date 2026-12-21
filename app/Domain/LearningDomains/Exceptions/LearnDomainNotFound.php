<?php

declare(strict_types=1);

namespace App\Domain\LearningDomains\Exceptions;

use RuntimeException;

final class LearnDomainNotFound extends RuntimeException
{
    public static function withId(int $id): self
    {
        return new self("Learn domain {$id} not found");
    }
}
