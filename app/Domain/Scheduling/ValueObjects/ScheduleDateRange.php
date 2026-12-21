<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Диапазон локальных дат (включительно), docs/scheduler.md §2.4.1/§2.4.2.
 *
 * Для доступного диапазона windows может быть null — тогда действует общее
 * (недельное) окно правила; пустой массив означает, что диапазон закрыт.
 * Для запрещённого диапазона окна не задаются (закрывается весь день).
 */
final readonly class ScheduleDateRange
{
    /**
     * @param list<TimeWindow>|null $windows
     */
    public function __construct(
        public LocalDate $from,
        public LocalDate $to,
        public ?array $windows = null,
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
    }

    /**
     * Доступный диапазон дат.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        TimeWindow::assertKnownKeys($data, ['from', 'to', 'windows']);

        if (!isset($data['from'], $data['to'])
            || !is_string($data['from'])
            || !is_string($data['to'])
        ) {
            throw new InvalidScheduleConstraint('Date range requires string "from" and "to"');
        }

        $windows = null;
        if (array_key_exists('windows', $data)) {
            if (!is_array($data['windows'])) {
                throw new InvalidScheduleConstraint('Date range windows must be an array');
            }

            $windows = array_map(static function (mixed $window): TimeWindow {
                if (!is_array($window)) {
                    throw new InvalidScheduleConstraint('Date range window must be an object');
                }

                return TimeWindow::fromArray($window);
            }, array_values($data['windows']));
        }

        return new self(new LocalDate($data['from']), new LocalDate($data['to']), $windows);
    }

    /**
     * Запрещённый диапазон дат (окна не поддерживаются).
     *
     * @param array<string, mixed> $data
     */
    public static function forbiddenFromArray(array $data): self
    {
        TimeWindow::assertKnownKeys($data, ['from', 'to']);

        if (!isset($data['from'], $data['to'])
            || !is_string($data['from'])
            || !is_string($data['to'])
        ) {
            throw new InvalidScheduleConstraint('Unavailable date range requires string "from" and "to"');
        }

        return new self(new LocalDate($data['from']), new LocalDate($data['to']));
    }

    public function contains(LocalDate $date): bool
    {
        return !$date->isBefore($this->from) && !$date->isAfter($this->to);
    }

    /**
     * @return array{from: string, to: string, windows?: list<array{from: string, to: string}>}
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

        return $result;
    }
}
