<?php

declare(strict_types=1);

namespace App\Domain\LearningDomains\ValueObjects;

use App\Domain\LearningDomains\Exceptions\InvalidDomainTitle;

/**
 * Название домена: непустая строка до 255 символов (learn_domains.title).
 */
final readonly class DomainTitle
{
    private const MAX_LENGTH = 255;

    public function __construct(public string $value)
    {
        $trimmed = trim($value);

        if ($trimmed === '') {
            throw new InvalidDomainTitle('DomainTitle must not be empty');
        }

        if (mb_strlen($trimmed) > self::MAX_LENGTH) {
            throw new InvalidDomainTitle(sprintf(
                'DomainTitle must be at most %d characters, got %d',
                self::MAX_LENGTH,
                mb_strlen($trimmed),
            ));
        }
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
