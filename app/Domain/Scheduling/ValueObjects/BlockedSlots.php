<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Запрещённые слоты конкретной локальной даты (docs/scheduler.md §2.4.2).
 * Запрет всегда сильнее разрешения.
 */
final readonly class BlockedSlots
{
    /**
     * @param list<TimeWindow> $windows
     */
    public function __construct(
        public LocalDate $date,
        public array $windows,
    ) {}

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        TimeWindow::assertKnownKeys($data, ['date', 'windows']);

        if (!isset($data['date'], $data['windows'])
            || !is_string($data['date'])
            || !is_array($data['windows'])
        ) {
            throw new InvalidScheduleConstraint('Unavailable slots entry requires date and windows array');
        }

        return new self(
            new LocalDate($data['date']),
            array_map(static function (mixed $window): TimeWindow {
                if (!is_array($window)) {
                    throw new InvalidScheduleConstraint('Unavailable slots window must be an object');
                }

                return TimeWindow::fromArray($window);
            }, array_values($data['windows'])),
        );
    }

    /**
     * @return array{date: string, windows: list<array{from: string, to: string}>}
     */
    public function toArray(): array
    {
        return [
            'date' => $this->date->value,
            'windows' => array_map(
                static fn (TimeWindow $window): array => $window->toArray(),
                $this->windows,
            ),
        ];
    }
}
