<?php

declare(strict_types=1);

namespace App\Domain\LearningDomains\Exceptions;

use RuntimeException;

final class DomainAccessDenied extends RuntimeException
{
    public static function forDomain(int $domainId): self
    {
        return new self("Access to learn domain {$domainId} denied");
    }

    public static function forAction(string $action): self
    {
        return new self("Access denied for action: {$action}");
    }
}
