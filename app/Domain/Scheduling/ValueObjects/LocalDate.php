<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Локальная календарная дата домена (Y-m-d) без времени и без зоны.
 *
 * Все расчёты «день» ведутся в timezone домена; сама дата — просто метка
 * локального календаря (docs/scheduler.md §2.2, §2.5.1).
 */
final readonly class LocalDate
{
    public function __construct(public string $value)
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));

        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw new InvalidScheduleConstraint("Invalid local date: {$value}");
        }
    }

    public static function fromDateTime(DateTimeImmutable $moment, DateTimeZone $timezone): self
    {
        return new self($moment->setTimezone($timezone)->format('Y-m-d'));
    }

    public function addDays(int $days): self
    {
        $date = new DateTimeImmutable($this->value . ' 00:00:00', new DateTimeZone('UTC'));

        return new self($date->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d'));
    }

    /**
     * Понедельник календарной недели (Пн–Вс) для этой даты.
     */
    public function startOfWeek(): self
    {
        $number = (int) (new DateTimeImmutable($this->value . ' 00:00:00', new DateTimeZone('UTC')))
            ->format('N');

        return $this->addDays(1 - $number);
    }

    public function weekday(): Weekday
    {
        $name = (new DateTimeImmutable($this->value . ' 00:00:00', new DateTimeZone('UTC')))->format('l');

        return match ($name) {
            'Monday' => Weekday::Monday,
            'Tuesday' => Weekday::Tuesday,
            'Wednesday' => Weekday::Wednesday,
            'Thursday' => Weekday::Thursday,
            'Friday' => Weekday::Friday,
            'Saturday' => Weekday::Saturday,
            default => Weekday::Sunday,
        };
    }

    public function isBefore(self $other): bool
    {
        return $this->value < $other->value;
    }

    /**
     * Число календарных дней от этой даты до другой (положительное, если
     * $other позже). Выходные и праздники учитываются как обычные дни.
     */
    public function daysUntil(self $other): int
    {
        $from = new DateTimeImmutable($this->value . ' 00:00:00', new DateTimeZone('UTC'));
        $to = new DateTimeImmutable($other->value . ' 00:00:00', new DateTimeZone('UTC'));

        return (int) $from->diff($to)->format('%r%a');
    }

    public function isAfter(self $other): bool
    {
        return $this->value > $other->value;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    /**
     * Начало локального дня как UTC-момент. Для несуществующего локального
     * времени (DST) PHP детерминированно сдвигает значение.
     */
    public function startOfDay(DateTimeZone $timezone): DateTimeImmutable
    {
        return new DateTimeImmutable($this->value . ' 00:00:00', $timezone);
    }

    public function endOfDay(DateTimeZone $timezone): DateTimeImmutable
    {
        return $this->addDays(1)->startOfDay($timezone);
    }

    /**
     * Локальный момент на N минутах от начала дня. PHP разрешает
     * несуществующее локальное время сдвигом; проверку на такой сдвиг
     * делает SchedulePlanner через expectedWallClock().
     */
    public function momentAtMinute(int $minuteOfDay, DateTimeZone $timezone): DateTimeImmutable
    {
        return $this->startOfDay($timezone)
            ->modify(sprintf('+%d minutes', $minuteOfDay));
    }

    /**
     * Ожидаемая локальная метка стены для N минут от начала дня, посчитанная
     * в «наивном» UTC-календаре. Используется для детекта DST-пропусков.
     */
    public function expectedWallClock(int $minuteOfDay): string
    {
        $naive = (new DateTimeImmutable($this->value . ' 00:00:00', new DateTimeZone('UTC')))
            ->modify(sprintf('+%d minutes', $minuteOfDay));

        return $naive->format('Y-m-d H:i');
    }
}
