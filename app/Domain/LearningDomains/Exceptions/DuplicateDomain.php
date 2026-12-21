<?php

declare(strict_types=1);

namespace App\Domain\LearningDomains\Exceptions;

use DomainException;

final class DuplicateDomain extends DomainException
{
    public static function forOwner(int $ownerId, string $type): self
    {
        return new self("User {$ownerId} already has a {$type} learn domain");
    }
}
