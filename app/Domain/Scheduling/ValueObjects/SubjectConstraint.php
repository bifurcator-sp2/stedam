<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Предметное ограничение правила домена (docs/scheduler.md §2.4.1):
 * {object, object_id, weekdays, windows}.
 *
 * В MVP предмет — курс. Агрегация уроков задаётся правилами плана.
 */
final readonly class SubjectConstraint
{
    /**
     * @param list<Weekday> $weekdays
     * @param list<TimeWindow> $windows
     */
    public function __construct(
        public PlanObject $object,
        public array $weekdays,
        public array $windows,
    ) {
        if ($weekdays === []) {
            throw new InvalidScheduleConstraint('Subject weekdays must not be empty');
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        TimeWindow::assertKnownKeys($data, ['object', 'object_id', 'weekdays', 'windows']);

        if (!isset($data['object'], $data['object_id'], $data['weekdays'], $data['windows'])
            || !is_string($data['object'])
            || !is_int($data['object_id'])
            || !is_array($data['weekdays'])
            || !is_array($data['windows'])
        ) {
            throw new InvalidScheduleConstraint(
                'Subject requires object, object_id, weekdays and windows'
            );
        }

        return new self(
            new PlanObject($data['object'], $data['object_id']),
            array_map(static function (mixed $day): Weekday {
                if (!is_string($day)) {
                    throw new InvalidScheduleConstraint('Subject weekday must be a string');
                }

                return Weekday::tryFrom($day)
                    ?? throw new InvalidScheduleConstraint("Unknown weekday code: {$day}");
            }, $data['weekdays']),
            array_map(static function (mixed $window): TimeWindow {
                if (!is_array($window)) {
                    throw new InvalidScheduleConstraint('Subject window must be an object');
                }

                return TimeWindow::fromArray($window);
            }, $data['windows']),
        );
    }

    public function matches(PlanObject $object): bool
    {
        return $this->object->equals($object);
    }

    /**
     * @return list<TimeWindow>
     */
    public function windowsForDate(LocalDate $date): array
    {
        if (!in_array($date->weekday(), $this->weekdays, true)) {
            return [];
        }

        return TimeWindow::union($this->windows);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'object' => $this->object->object,
            'object_id' => $this->object->objectId,
            'weekdays' => array_map(static fn (Weekday $day): string => $day->value, $this->weekdays),
            'windows' => array_map(static fn (TimeWindow $window): array => $window->toArray(), $this->windows),
        ];
    }
}
