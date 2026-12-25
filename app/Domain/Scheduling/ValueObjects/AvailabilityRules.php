<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Доступность по дням и слотам (docs/scheduler.md §2.4.1, §2.4.2).
 *
 * Для правил домена (additive = true):
 *  - разрешающие слои объединяются (union): недельный шаблон, диапазоны дат,
 *    конкретные даты/слоты; более конкретные разрешения не сужают общие;
 *  - запрещающие правила (unavailable_dates / unavailable_date_ranges /
 *    unavailable_slots) применяются последними и всегда сильнее разрешения;
 *  - null из windowsFor() означает, что правил доступности на дату нет и
 *    планировщик берёт базовый календарь; явные даты/диапазоны/слоты могут
 *    открывать дни и часы, закрытые базовым календарём и общим шаблоном.
 *
 * Для правил плана (additive = false) сохраняется узкая семантика:
 * exceptions заменяют недельный шаблон на дату, пустой windows закрывает день.
 */
final readonly class AvailabilityRules
{
    /**
     * @param list<AvailabilityDay> $weekly
     * @param list<ScheduleException> $exceptions
     * @param list<ScheduleDateRange> $availableDateRanges
     * @param list<ScheduleDateRange> $unavailableDateRanges
     * @param list<LocalDate> $unavailableDates
     * @param list<BlockedSlots> $unavailableSlots
     */
    public function __construct(
        public array $weekly = [],
        public array $exceptions = [],
        public array $availableDateRanges = [],
        public array $unavailableDateRanges = [],
        public array $unavailableDates = [],
        public array $unavailableSlots = [],
        private bool $additive = false,
    ) {
        $seen = [];
        foreach ($exceptions as $exception) {
            if (!$exception instanceof ScheduleException) {
                throw new InvalidScheduleConstraint('Availability exception must be a ScheduleException');
            }
            if (isset($seen[$exception->date->value])) {
                throw new InvalidScheduleConstraint(
                    "Duplicate exception date {$exception->date->value}"
                );
            }
            $seen[$exception->date->value] = true;
        }

        foreach ($weekly as $entry) {
            if (!$entry instanceof AvailabilityDay) {
                throw new InvalidScheduleConstraint('Availability entry must be an AvailabilityDay');
            }
        }
        foreach ($availableDateRanges as $range) {
            if (!$range instanceof ScheduleDateRange) {
                throw new InvalidScheduleConstraint('Available date range must be a ScheduleDateRange');
            }
        }
        foreach ($unavailableDateRanges as $range) {
            if (!$range instanceof ScheduleDateRange) {
                throw new InvalidScheduleConstraint('Unavailable date range must be a ScheduleDateRange');
            }
        }
        $seenDates = [];
        foreach ($unavailableDates as $date) {
            if (!$date instanceof LocalDate) {
                throw new InvalidScheduleConstraint('Unavailable date must be a LocalDate');
            }
            if (isset($seenDates[$date->value])) {
                throw new InvalidScheduleConstraint("Duplicate unavailable date {$date->value}");
            }
            $seenDates[$date->value] = true;
        }
        foreach ($unavailableSlots as $blocked) {
            if (!$blocked instanceof BlockedSlots) {
                throw new InvalidScheduleConstraint('Unavailable slots entry must be BlockedSlots');
            }
        }
    }

    /**
     * @param array<mixed> $availability
     * @param array<mixed> $exceptions
     * @param array<mixed> $availableDateRanges
     * @param array<mixed> $unavailableDateRanges
     * @param array<mixed> $unavailableDates
     * @param array<mixed> $unavailableSlots
     */
    public static function fromArray(
        array $availability,
        array $exceptions,
        array $availableDateRanges = [],
        array $unavailableDateRanges = [],
        array $unavailableDates = [],
        array $unavailableSlots = [],
        bool $additive = false,
    ): self {
        return new self(
            array_map(static function (mixed $entry): AvailabilityDay {
                if (!is_array($entry)) {
                    throw new InvalidScheduleConstraint('Availability entry must be an object');
                }

                return AvailabilityDay::fromArray($entry);
            }, array_values($availability)),
            array_map(static function (mixed $entry): ScheduleException {
                if (!is_array($entry)) {
                    throw new InvalidScheduleConstraint('Exception entry must be an object');
                }

                return ScheduleException::fromArray($entry);
            }, array_values($exceptions)),
            array_map(static function (mixed $entry): ScheduleDateRange {
                if (!is_array($entry)) {
                    throw new InvalidScheduleConstraint('Available date range entry must be an object');
                }

                return ScheduleDateRange::fromArray($entry);
            }, array_values($availableDateRanges)),
            array_map(static function (mixed $entry): ScheduleDateRange {
                if (!is_array($entry)) {
                    throw new InvalidScheduleConstraint('Unavailable date range entry must be an object');
                }

                return ScheduleDateRange::forbiddenFromArray($entry);
            }, array_values($unavailableDateRanges)),
            array_map(static function (mixed $entry): LocalDate {
                if (!is_string($entry)) {
                    throw new InvalidScheduleConstraint('Unavailable date must be a string');
                }

                return new LocalDate($entry);
            }, array_values($unavailableDates)),
            array_map(static function (mixed $entry): BlockedSlots {
                if (!is_array($entry)) {
                    throw new InvalidScheduleConstraint('Unavailable slots entry must be an object');
                }

                return BlockedSlots::fromArray($entry);
            }, array_values($unavailableSlots)),
            $additive,
        );
    }

    public function isAdditive(): bool
    {
        return $this->additive;
    }

    /**
     * @param list<TimeWindow>|null $baseTimeWindows общие суточные окна базового
     *        календаря (для правил домена, когда availability не задан, а windows
     *        разрешающей даты/диапазона опущен)
     * @return list<TimeWindow>|null
     */
    public function windowsFor(LocalDate $date, ?array $baseTimeWindows = null): ?array
    {
        if ($this->isUnavailableDate($date)) {
            return [];
        }

        return $this->additive
            ? $this->additiveWindowsFor($date, $baseTimeWindows)
            : $this->legacyWindowsFor($date);
    }

    /**
     * Есть ли для даты явное разрешение (диапазон или конкретная дата/слот),
     * способное перекрыть закрытый базовым календарём день.
     */
    public function hasExplicitAllowFor(LocalDate $date): bool
    {
        foreach ($this->availableDateRanges as $range) {
            if ($range->matches($date)) {
                return true;
            }
        }

        foreach ($this->exceptions as $exception) {
            if ($exception->date->equals($date)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Запрещённые окна конкретной даты (вычитаются из итоговой доступности
     * уже после пересечения всех разрешающих слоёв).
     *
     * @return list<TimeWindow>
     */
    public function unavailableWindowsFor(LocalDate $date): array
    {
        $windows = [];

        foreach ($this->unavailableSlots as $blocked) {
            if ($blocked->date->equals($date)) {
                foreach ($blocked->windows as $window) {
                    $windows[] = $window;
                }
            }
        }

        foreach ($this->unavailableDateRanges as $range) {
            if ($range->matches($date) && $range->windows !== null) {
                foreach ($range->windows as $window) {
                    $windows[] = $window;
                }
            }
        }

        return TimeWindow::union($windows);
    }

    public function isEmpty(): bool
    {
        return $this->weekly === []
            && $this->exceptions === []
            && $this->availableDateRanges === []
            && $this->unavailableDateRanges === []
            && $this->unavailableDates === []
            && $this->unavailableSlots === [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $result = [];

        if ($this->weekly !== []) {
            $result['availability'] = array_map(
                static fn (AvailabilityDay $entry): array => $entry->toArray(),
                $this->weekly,
            );
        }
        if ($this->availableDateRanges !== []) {
            $result['available_date_ranges'] = array_map(
                static fn (ScheduleDateRange $range): array => $range->toArray(),
                $this->availableDateRanges,
            );
        }
        if ($this->exceptions !== []) {
            $result['exceptions'] = array_map(
                static fn (ScheduleException $exception): array => $exception->toArray(),
                $this->exceptions,
            );
        }
        if ($this->unavailableDateRanges !== []) {
            $result['unavailable_date_ranges'] = array_map(
                static fn (ScheduleDateRange $range): array => $range->toArray(),
                $this->unavailableDateRanges,
            );
        }
        if ($this->unavailableDates !== []) {
            $result['unavailable_dates'] = array_map(
                static fn (LocalDate $date): string => $date->value,
                $this->unavailableDates,
            );
        }
        if ($this->unavailableSlots !== []) {
            $result['unavailable_slots'] = array_map(
                static fn (BlockedSlots $blocked): array => $blocked->toArray(),
                $this->unavailableSlots,
            );
        }

        return $result;
    }

    /**
     * @return list<TimeWindow>|null
     */
    private function legacyWindowsFor(LocalDate $date): ?array
    {
        foreach ($this->exceptions as $exception) {
            if ($exception->date->equals($date)) {
                return TimeWindow::union($exception->windows ?? []);
            }
        }

        $weekly = $this->weeklyWindowsFor($date);
        if ($weekly === null) {
            return null;
        }

        return $weekly;
    }

    /**
     * @param list<TimeWindow>|null $baseTimeWindows
     * @return list<TimeWindow>|null
     */
    private function additiveWindowsFor(LocalDate $date, ?array $baseTimeWindows): ?array
    {
        $weekly = $this->weeklyWindowsFor($date);
        $general = $this->generalWindows();
        $allowed = $weekly ?? [];
        $hasRuleAvailability = $weekly !== null;
        $hasExplicitWindows = false;

        foreach ($this->availableDateRanges as $range) {
            if (!$range->matches($date)) {
                continue;
            }

            $windows = $range->windows ?? $general ?? $baseTimeWindows;
            if ($windows === null) {
                continue;
            }

            if ($windows !== []) {
                $hasExplicitWindows = true;
            }

            foreach ($windows as $window) {
                $allowed[] = $window;
            }
        }

        foreach ($this->exceptions as $exception) {
            if (!$exception->date->equals($date)) {
                continue;
            }

            $windows = $exception->windows ?? $general ?? $baseTimeWindows;
            if ($windows === null) {
                continue;
            }

            if ($windows !== []) {
                $hasExplicitWindows = true;
            }

            foreach ($windows as $window) {
                $allowed[] = $window;
            }
        }

        if (!$hasRuleAvailability && !$hasExplicitWindows) {
            return null;
        }

        return TimeWindow::union($allowed);
    }

    /**
     * @return list<TimeWindow>|null
     */
    private function weeklyWindowsFor(LocalDate $date): ?array
    {
        if ($this->weekly === []) {
            return null;
        }

        $windows = [];
        $weekday = $date->weekday();

        foreach ($this->weekly as $entry) {
            if ($entry->matches($weekday)) {
                foreach ($entry->windows as $window) {
                    $windows[] = $window;
                }
            }
        }

        return TimeWindow::union($windows);
    }

    /**
     * Общие окна всех дней недели (без фильтра по дню недели).
     *
     * @return list<TimeWindow>|null
     */
    private function generalWindows(): ?array
    {
        if ($this->weekly === []) {
            return null;
        }

        $windows = [];

        foreach ($this->weekly as $entry) {
            foreach ($entry->windows as $window) {
                $windows[] = $window;
            }
        }

        return TimeWindow::union($windows);
    }

    public function isUnavailableDate(LocalDate $date): bool
    {
        foreach ($this->unavailableDates as $unavailable) {
            if ($unavailable->equals($date)) {
                return true;
            }
        }

        foreach ($this->unavailableDateRanges as $range) {
            if ($range->windows === null && $range->matches($date)) {
                return true;
            }
        }

        return false;
    }
}
