<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

/**
 * День недели в JSON-расписании: MO..SU (docs/scheduler.md §2.4).
 */
enum Weekday: string
{
    case Monday = 'MO';
    case Tuesday = 'TU';
    case Wednesday = 'WE';
    case Thursday = 'TH';
    case Friday = 'FR';
    case Saturday = 'SA';
    case Sunday = 'SU';

    /**
     * @return list<string>
     */
    public static function codes(): array
    {
        return array_map(static fn (self $day): string => $day->value, self::cases());
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::Monday => 'Пн',
            self::Tuesday => 'Вт',
            self::Wednesday => 'Ср',
            self::Thursday => 'Чт',
            self::Friday => 'Пт',
            self::Saturday => 'Сб',
            self::Sunday => 'Вс',
        };
    }
}
