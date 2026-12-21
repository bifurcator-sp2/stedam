<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Правила домена (learn_domains.rules, формат v1, docs/scheduler.md §2.4.2).
 *
 * Разрешающие слои объединяются (union), запреты сильнее любого разрешения:
 *  - availability — недельные дни/окна (по умолчанию Пн–Пт 08:00–14:00);
 *  - available_date_ranges — доступные диапазоны дат;
 *  - exceptions — доступные конкретные даты/слоты конкретных дат;
 *  - unavailable_date_ranges / unavailable_dates — запрещённые даты;
 *  - unavailable_slots — запрещённые слоты конкретных дат;
 *  - limits.max_minutes_per_day — дневная ёмкость домена;
 *  - subjects — предметные ограничения.
 */
final readonly class ScheduleRules
{
    /**
     * @param list<SubjectConstraint> $subjects
     */
    private function __construct(
        private AvailabilityRules $availability,
        private ?int $maxMinutesPerDay,
        private array $subjects,
    ) {}

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        TimeWindow::assertKnownKeys($data, [
            'version',
            'availability',
            'available_date_ranges',
            'exceptions',
            'unavailable_date_ranges',
            'unavailable_dates',
            'unavailable_slots',
            'limits',
            'subjects',
        ]);

        if (!array_key_exists('version', $data) || $data['version'] !== 1) {
            throw new InvalidScheduleConstraint('Schedule rules require "version": 1');
        }

        $availability = $data['availability'] ?? [];
        $exceptions = $data['exceptions'] ?? [];
        $availableDateRanges = $data['available_date_ranges'] ?? [];
        $unavailableDateRanges = $data['unavailable_date_ranges'] ?? [];
        $unavailableDates = $data['unavailable_dates'] ?? [];
        $unavailableSlots = $data['unavailable_slots'] ?? [];

        foreach ([
            'availability' => $availability,
            'exceptions' => $exceptions,
            'available_date_ranges' => $availableDateRanges,
            'unavailable_date_ranges' => $unavailableDateRanges,
            'unavailable_dates' => $unavailableDates,
            'unavailable_slots' => $unavailableSlots,
        ] as $field => $value) {
            if (!is_array($value)) {
                throw new InvalidScheduleConstraint("{$field} must be an array");
            }
        }

        $limits = $data['limits'] ?? [];
        if (!is_array($limits)) {
            throw new InvalidScheduleConstraint('limits must be an object');
        }
        TimeWindow::assertKnownKeys($limits, ['max_minutes_per_day']);

        $maxMinutes = $limits['max_minutes_per_day'] ?? null;
        if ($maxMinutes !== null) {
            if (!is_int($maxMinutes) || $maxMinutes < 1 || $maxMinutes > 1440) {
                throw new InvalidScheduleConstraint('max_minutes_per_day must be between 1 and 1440');
            }
        }

        $subjectsData = $data['subjects'] ?? [];
        if (!is_array($subjectsData)) {
            throw new InvalidScheduleConstraint('subjects must be an array');
        }

        return new self(
            AvailabilityRules::fromArray(
                availability: $availability,
                exceptions: $exceptions,
                availableDateRanges: $availableDateRanges,
                unavailableDateRanges: $unavailableDateRanges,
                unavailableDates: $unavailableDates,
                unavailableSlots: $unavailableSlots,
                additive: true,
            ),
            $maxMinutes,
            array_map(static function (mixed $subject): SubjectConstraint {
                if (!is_array($subject)) {
                    throw new InvalidScheduleConstraint('Subject entry must be an object');
                }

                return SubjectConstraint::fromArray($subject);
            }, array_values($subjectsData)),
        );
    }

    /**
     * Правило по умолчанию: доступность Пн–Пт 08:00–14:00 из §1 и не более
     * 12 часов в день (docs/scheduler.md §1, §2.3.4).
     */
    public static function defaultForDomain(int $maxMinutesPerDay = 720): self
    {
        $defaultAvailability = new AvailabilityRules(
            weekly: [
                new AvailabilityDay(
                    weekdays: [
                        Weekday::Monday,
                        Weekday::Tuesday,
                        Weekday::Wednesday,
                        Weekday::Thursday,
                        Weekday::Friday,
                    ],
                    windows: [new TimeWindow(8 * 60, 14 * 60)],
                ),
            ],
        );

        return new self($defaultAvailability, $maxMinutesPerDay, []);
    }

    public function availability(): AvailabilityRules
    {
        return $this->availability;
    }

    public function maxMinutesPerDay(): ?int
    {
        return $this->maxMinutesPerDay;
    }

    /**
     * Копия правил без предметных ограничений.
     *
     * Нужна песочнице: виртуальные курсы не имеют реального object_id, поэтому
     * subjects домена к ним не применяются (docs/scheduler-api-spec.md §4.4).
     * Остальные правила домена сохраняются.
     */
    public function withoutSubjects(): self
    {
        if ($this->subjects === []) {
            return $this;
        }

        return new self($this->availability, $this->maxMinutesPerDay, []);
    }

    /**
     * @return list<SubjectConstraint>
     */
    public function subjects(): array
    {
        return $this->subjects;
    }

    /**
     * @return list<SubjectConstraint>
     */
    public function matchingSubjects(PlanObject $object): array
    {
        return array_values(array_filter(
            $this->subjects,
            static fn (SubjectConstraint $subject): bool => $subject->matches($object),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $result = ['version' => 1] + $this->availability->toArray();

        if ($this->maxMinutesPerDay !== null) {
            $result['limits'] = ['max_minutes_per_day' => $this->maxMinutesPerDay];
        }

        if ($this->subjects !== []) {
            $result['subjects'] = array_map(
                static fn (SubjectConstraint $subject): array => $subject->toArray(),
                $this->subjects,
            );
        }

        return $result;
    }
}
