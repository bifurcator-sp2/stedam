<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Диапазон локальных дат (включительно), docs/scheduler.md §2.4.1/§2.4.2.
 *
 * Для доступного диапазона windows может быть null — тогда действует общее
 * (недельное) окно правила; пустой массив означает, что диапазон закрыт.
 * Запрещённый диапазон без windows закрывает день целиком; с windows
 * вычитает только указанные интервалы. weekdays ограничивает действие
 * диапазона днями недели (null — все дни).
 */
final readonly class ScheduleDateRange
{
    /**
     * @param list<TimeWindow>|null $windows
     * @param list<Weekday>|null $weekdays
     */
    public function __construct(
        public LocalDate $from,
        public LocalDate $to,
        public ?array $windows = null,
        public ?array $weekdays = null,
    ) {
        if ($from->isAfter($to)) {
            throw new InvalidScheduleConstraint(
                "Date range start {$from->value} must not be after end {$to->value}"
            );
        }

        if ($windows !== null) {
            foreach ($windows as $window) {
                if (!$window instanceof TimeWindow) {
                    throw new InvalidScheduleConstraint('Date range window must be a TimeWindow');
                }
            }
        }

        if ($weekdays !== null) {
            $seen = [];
            foreach ($weekdays as $weekday) {
                if (!$weekday instanceof Weekday) {
                    throw new InvalidScheduleConstraint('Date range weekday must be a Weekday');
                }
                if (isset($seen[$weekday->value])) {
                    throw new InvalidScheduleConstraint("Duplicate date range weekday {$weekday->value}");
                }
                $seen[$weekday->value] = true;
            }
        }
    }

    /**
     * Доступный диапазон дат.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        TimeWindow::assertKnownKeys($data, ['from', 'to', 'windows', 'weekdays']);

        if (!isset($data['from'], $data['to'])
            || !is_string($data['from'])
            || !is_string($data['to'])
        ) {
            throw new InvalidScheduleConstraint('Date range requires string "from" and "to"');
        }

        return new self(
            new LocalDate($data['from']),
            new LocalDate($data['to']),
            self::parseWindows($data),
            self::parseWeekdays($data),
        );
    }

    /**
     * Запрещённый диапазон дат. Без windows закрывает день, с windows
     * вычитает указанные интервалы.
     *
     * @param array<string, mixed> $data
     */
    public static function forbiddenFromArray(array $data): self
    {
        TimeWindow::assertKnownKeys($data, ['from', 'to', 'windows', 'weekdays']);

        if (!isset($data['from'], $data['to'])
            || !is_string($data['from'])
            || !is_string($data['to'])
        ) {
            throw new InvalidScheduleConstraint('Unavailable date range requires string "from" and "to"');
        }

        return new self(
            new LocalDate($data['from']),
            new LocalDate($data['to']),
            self::parseWindows($data),
            self::parseWeekdays($data),
        );
    }

    public function contains(LocalDate $date): bool
    {
        return !$date->isBefore($this->from) && !$date->isAfter($this->to);
    }

    public function matches(LocalDate $date): bool
    {
        if (!$this->contains($date)) {
            return false;
        }

        if ($this->weekdays === null) {
            return true;
        }

        return in_array($date->weekday(), $this->weekdays, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $result = [
            'from' => $this->from->value,
            'to' => $this->to->value,
        ];

        if ($this->windows !== null) {
            $result['windows'] = array_map(
                static fn (TimeWindow $window): array => $window->toArray(),
                $this->windows,
            );
        }
        if ($this->weekdays !== null) {
            $result['weekdays'] = array_map(
                static fn (Weekday $weekday): string => $weekday->value,
                $this->weekdays,
            );
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<TimeWindow>|null
     */
    private static function parseWindows(array $data): ?array
    {
        if (!array_key_exists('windows', $data)) {
            return null;
        }
        if (!is_array($data['windows'])) {
            throw new InvalidScheduleConstraint('Date range windows must be an array');
        }

        return array_map(static function (mixed $window): TimeWindow {
            if (!is_array($window)) {
                throw new InvalidScheduleConstraint('Date range window must be an object');
            }

            return TimeWindow::fromArray($window);
        }, array_values($data['windows']));
    }

    /**
     * @param array<string, mixed> $data
     * @return list<Weekday>|null
     */
    private static function parseWeekdays(array $data): ?array
    {
        if (!array_key_exists('weekdays', $data)) {
            return null;
        }
        if (!is_array($data['weekdays'])) {
            throw new InvalidScheduleConstraint('Date range weekdays must be an array');
        }

        $weekdays = [];
        foreach ($data['weekdays'] as $code) {
            if (!is_string($code)) {
                throw new InvalidScheduleConstraint('Date range weekday must be a string');
            }
            $weekday = Weekday::tryFrom($code)
                ?? throw new InvalidScheduleConstraint("Unknown date range weekday: {$code}");
            $weekdays[$weekday->value] = $weekday;
        }

        $ordered = [];
        foreach (Weekday::cases() as $weekday) {
            if (isset($weekdays[$weekday->value])) {
                $ordered[] = $weekday;
            }
        }

        return $ordered === [] ? [] : $ordered;
    }
}
