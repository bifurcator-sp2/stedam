<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\Services;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\TimeWindow;
use App\Domain\Scheduling\ValueObjects\Weekday;

/**
 * Базовый календарь рабочих дней/окон и праздников (docs/scheduler.md §2.5.1).
 *
 * Чистый доменный объект: конфигурацию передаёт application-слой.
 * Праздник — глобальная дата Y-m-d, закрывающая локальный день домена.
 */
final readonly class WorkingCalendar
{
    /**
     * @param list<Weekday> $workingWeekdays
     * @param list<TimeWindow> $windows
     * @param array<string, true> $holidays
     */
    private function __construct(
        private array $workingWeekdays,
        private array $windows,
        private array $holidays,
    ) {}

    /**
     * @param array<string, mixed> $config
     */
    public static function fromConfigArray(array $config): self
    {
        $weekdaysCodes = $config['weekdays'] ?? ['MO', 'TU', 'WE', 'TH', 'FR'];
        if (!is_array($weekdaysCodes) || $weekdaysCodes === []) {
            throw new InvalidScheduleConstraint('Working calendar weekdays must be a non-empty array');
        }

        $weekdays = [];
        foreach ($weekdaysCodes as $code) {
            if (!is_string($code)) {
                throw new InvalidScheduleConstraint('Working calendar weekday must be a string');
            }
            $weekdays[] = Weekday::tryFrom($code)
                ?? throw new InvalidScheduleConstraint("Unknown weekday code: {$code}");
        }

        $windowData = $config['windows'] ?? [['from' => '08:00', 'to' => '20:00']];
        if (!is_array($windowData)) {
            throw new InvalidScheduleConstraint('Working calendar windows must be an array');
        }

        $windows = [];
        foreach ($windowData as $window) {
            if (!is_array($window)) {
                throw new InvalidScheduleConstraint('Working calendar window must be an object');
            }
            $windows[] = TimeWindow::fromArray($window);
        }

        $holidaysData = $config['holidays'] ?? [];
        if (!is_array($holidaysData)) {
            throw new InvalidScheduleConstraint('Working calendar holidays must be an array');
        }

        $holidays = [];
        foreach ($holidaysData as $holiday) {
            if (!is_string($holiday)) {
                throw new InvalidScheduleConstraint('Working calendar holiday must be a date string');
            }
            $holidays[(new LocalDate($holiday))->value] = true;
        }

        return new self(
            $weekdays,
            TimeWindow::union($windows),
            $holidays,
        );
    }

    /**
     * @param list<Weekday> $workingWeekdays
     * @param list<TimeWindow> $windows
     * @param list<string> $holidays
     */
    public static function create(array $workingWeekdays, array $windows, array $holidays = []): self
    {
        $holidayMap = [];
        foreach ($holidays as $holiday) {
            $holidayMap[(new LocalDate($holiday))->value] = true;
        }

        return new self($workingWeekdays, TimeWindow::union($windows), $holidayMap);
    }

    public static function default(): self
    {
        return new self(
            [Weekday::Monday, Weekday::Tuesday, Weekday::Wednesday, Weekday::Thursday, Weekday::Friday],
            [new TimeWindow(8 * 60, 20 * 60)],
            [],
        );
    }

    /**
     * @return list<TimeWindow>
     */
    public function windowsFor(LocalDate $date): array
    {
        if (isset($this->holidays[$date->value])) {
            return [];
        }

        if (!in_array($date->weekday(), $this->workingWeekdays, true)) {
            return [];
        }

        return $this->windows;
    }

    public function isWorkingDay(LocalDate $date): bool
    {
        return $this->windowsFor($date) !== [];
    }

    public function isHoliday(LocalDate $date): bool
    {
        return isset($this->holidays[$date->value]);
    }

    /**
     * Общие суточные окна базового календаря независимо от дня недели и
     * праздников — fallback для правил домена, когда availability не задан.
     *
     * @return list<TimeWindow>
     */
    public function timeWindows(): array
    {
        return $this->windows;
    }
}
