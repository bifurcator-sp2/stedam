<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Исключение на конкретную локальную дату (docs/scheduler.md §2.4.1).
 *
 * В правилах плана пустой windows закрывает день. В правилах домена windows
 * необязателен: отсутствие означает «открыть дату с общими окнами», пустой
 * массив ничего не добавляет (закрытие даты — через unavailable_dates).
 */
final readonly class ScheduleException
{
    /**
     * @param list<TimeWindow>|null $windows
     */
    public function __construct(
        public LocalDate $date,
        public ?array $windows = null,
    ) {
        if ($windows !== null) {
            foreach ($windows as $window) {
                if (!$window instanceof TimeWindow) {
                    throw new InvalidScheduleConstraint('Exception window must be a TimeWindow');
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        TimeWindow::assertKnownKeys($data, ['date', 'windows']);

        if (!isset($data['date']) || !is_string($data['date'])) {
            throw new InvalidScheduleConstraint('Exception requires date');
        }

        $windows = null;
        if (array_key_exists('windows', $data)) {
            if (!is_array($data['windows'])) {
                throw new InvalidScheduleConstraint('Exception windows must be an array');
            }

            $windows = array_map(static function (mixed $window): TimeWindow {
                if (!is_array($window)) {
                    throw new InvalidScheduleConstraint('Exception window must be an object');
                }

                return TimeWindow::fromArray($window);
            }, array_values($data['windows']));
        }

        return new self(new LocalDate($data['date']), $windows);
    }

    /**
     * @return array{date: string, windows?: list<array{from: string, to: string}>}
     */
    public function toArray(): array
    {
        $result = ['date' => $this->date->value];

        if ($this->windows !== null) {
            $result['windows'] = array_map(
                static fn (TimeWindow $window): array => $window->toArray(),
                $this->windows,
            );
        }

        return $result;
    }
}
