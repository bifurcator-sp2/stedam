<?php

declare(strict_types=1);

namespace App\Domain\LearningDomains\ValueObjects;

use App\Domain\LearningDomains\Exceptions\InvalidTimezone;
use DateTimeZone;

/**
 * Часовой пояс домена — IANA-идентификатор (docs/scheduler.md §2.3.1).
 *
 * Не принимаем сокращения/смещения вроде «MSK» или «+03:00»: все расчёты
 * локальных дней и DST должны опираться на IANA-зону.
 */
final readonly class Timezone
{
    public function __construct(public string $value)
    {
        if ($value === ''
            || !in_array($value, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
        ) {
            throw new InvalidTimezone("Invalid IANA timezone: {$value}");
        }
    }

    public function toDateTimeZone(): DateTimeZone
    {
        return new DateTimeZone($this->value);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
