<?php

declare(strict_types=1);

namespace App\Domain\LearningDomains\ValueObjects;

use App\Domain\LearningDomains\Exceptions\InvalidDomainDescription;

/**
 * Описание домена; null — описание не задано.
 */
final readonly class DomainDescription
{
    private const MAX_LENGTH = 5000;

    public function __construct(public ?string $value)
    {
        if ($value !== null && mb_strlen($value) > self::MAX_LENGTH) {
            throw new InvalidDomainDescription(sprintf(
                'DomainDescription must be at most %d characters, got %d',
                self::MAX_LENGTH,
                mb_strlen($value),
            ));
        }
    }

    public static function empty(): self
    {
        return new self(null);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
