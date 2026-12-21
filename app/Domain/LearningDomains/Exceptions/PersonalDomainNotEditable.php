<?php

declare(strict_types=1);

namespace App\Domain\LearningDomains\Exceptions;

use DomainException;

final class PersonalDomainNotEditable extends DomainException
{
    public static function forId(int $id): self
    {
        return new self("Personal learn domain {$id} cannot be edited or deleted by users");
    }
}
