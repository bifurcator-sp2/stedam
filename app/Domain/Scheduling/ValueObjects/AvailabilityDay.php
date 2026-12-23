<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Недельный шаблон доступности (docs/scheduler.md §2.4.1):
 * {weekdays: ["MO", ...], windows: [{from, to}]}.
 */
final readonly class AvailabilityDay
{
    /**
     * @param list<Weekday> $weekdays
     * @param list<TimeWindow> $windows
     */
    public function __construct(
        public array $weekdays,
        public array $windows,
    ) {
        if ($weekdays === []) {
            throw new InvalidScheduleConstraint('Availability weekdays must not be empty');
        }

        $seen = [];
        foreach ($weekdays as $weekday) {
            if (!$weekday instanceof Weekday) {
                throw new InvalidScheduleConstraint('Availability weekday must be a Weekday');
            }
            if (isset($seen[$weekday->value])) {
                throw new InvalidScheduleConstraint("Duplicate weekday {$weekday->value}");
            }
            $seen[$weekday->value] = true;
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        TimeWindow::assertKnownKeys($data, ['weekdays', 'windows']);

        if (!isset($data['weekdays']) || !is_array($data['weekdays'])) {
            throw new InvalidScheduleConstraint('Availability requires weekdays array');
        }

        $windows = $data['windows'] ?? [];
        if (!is_array($windows)) {
            throw new InvalidScheduleConstraint('Availability windows must be an array');
        }

        return new self(
            array_map(static fn (mixed $day): Weekday => self::parseWeekday($day), $data['weekdays']),
            array_map(static fn (mixed $window): TimeWindow => self::parseWindow($window), $windows),
        );
    }

    public function matches(Weekday $weekday): bool
    {
        return in_array($weekday, $this->weekdays, true);
    }

    /**
     * @return array{weekdays: list<string>, windows: list<array{from: string, to: string}>}
     */
    public function toArray(): array
    {
        return [
            'weekdays' => array_map(static fn (Weekday $day): string => $day->value, $this->weekdays),
            'windows' => array_map(static fn (TimeWindow $window): array => $window->toArray(), $this->windows),
        ];
    }

    private static function parseWeekday(mixed $value): Weekday
    {
        if (!is_string($value)) {
            throw new InvalidScheduleConstraint('Weekday must be a string code');
        }

        return Weekday::tryFrom($value)
            ?? throw new InvalidScheduleConstraint("Unknown weekday code: {$value}");
    }

    private static function parseWindow(mixed $value): TimeWindow
    {
        if (!is_array($value)) {
            throw new InvalidScheduleConstraint('Window must be an object');
        }

        return TimeWindow::fromArray($value);
    }
}
