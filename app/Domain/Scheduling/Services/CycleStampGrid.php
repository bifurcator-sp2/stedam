<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\Services;

use App\Domain\LearningDomains\ValueObjects\Timezone;
use App\Domain\Scheduling\ValueObjects\CycleSlot;
use App\Domain\Scheduling\ValueObjects\LessonSchedule;
use App\Domain\Scheduling\ValueObjects\LessonWeek;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
use App\Domain\Scheduling\ValueObjects\TimeInterval;
use App\Domain\Scheduling\ValueObjects\TimeWindow;
use App\Domain\Scheduling\ValueObjects\Weekday;
use DateTimeZone;

/**
 * Сетка слотов n-недельного штампа: перевод координаты CycleSlot
 * (week/day/slot) в абсолютный интервал опорного цикла и обратно.
 *
 * Использует lesson_schedule домена (или legacy-сетку периодичного
 * домена). День недели, не входящий в lesson_schedule.weekdays, всё равно
 * получает недельную сетку: ручная правка штампа имеет приоритет над
 * доступностью и может поставить урок в любой слот сетки, включая выходной.
 */
final readonly class CycleStampGrid
{
    public function __construct(
        private LessonSchedule $schedule,
        private int $periodLength,
    ) {}

    public static function fromRules(ScheduleRules $rules): ?self
    {
        $schedule = $rules->lessonSchedule() ?? $rules->legacyPeriodicLessonSchedule();

        if ($schedule === null) {
            return null;
        }

        return new self($schedule, $rules->periodical()->periodLength);
    }

    public function intervalFor(
        CycleSlot $slot,
        LocalDate $cycleStart,
        Timezone $timezone,
    ): ?TimeInterval {
        if ($slot->week > $this->periodLength) {
            return null;
        }

        $window = $this->windowFor($slot);
        if ($window === null) {
            return null;
        }

        $date = $cycleStart->addDays(
            ($slot->week - 1) * 7 + self::weekdayOffset($slot->weekday),
        );
        $tz = $timezone->toDateTimeZone();

        $start = self::exactMoment($date, $window->startMinute, $tz);
        $end = self::exactMoment($date, $window->endMinute, $tz);

        if ($start === null || $end === null) {
            return null;
        }

        $utc = new DateTimeZone('UTC');

        return new TimeInterval(
            $start->setTimezone($utc),
            $end->setTimezone($utc),
        );
    }

    public function slotForInterval(
        TimeInterval $interval,
        LocalDate $cycleStart,
        Timezone $timezone,
    ): ?CycleSlot {
        $tz = $timezone->toDateTimeZone();
        $localStart = $interval->start->setTimezone($tz);
        $date = LocalDate::fromDateTime($localStart, $tz);
        $offset = $cycleStart->daysUntil($date);

        if ($offset < 0 || $offset >= $this->periodLength * 7) {
            return null;
        }

        $week = intdiv($offset, 7) + 1;
        $weekday = $date->weekday();
        $minute = (int) $localStart->format('G') * 60 + (int) $localStart->format('i');

        foreach ($this->weekFor($week - 1)->slotsFor($weekday) as $index => $window) {
            // Плановые окна могут сузить слот сетки (например, начать его
            // позже). Координата штампа всё равно определяется слотом
            // доменной сетки, внутри которого начинается интервал.
            if ($minute >= $window->startMinute && $minute < $window->endMinute) {
                return new CycleSlot($week, $weekday, $index + 1);
            }
        }

        return null;
    }

    private function windowFor(CycleSlot $slot): ?TimeWindow
    {
        $windows = $this->weekFor($slot->week - 1)->slotsFor($slot->weekday);

        return $windows[$slot->slot - 1] ?? null;
    }

    private function weekFor(int $weekIndex): LessonWeek
    {
        $count = max(1, count($this->schedule->weeks));
        $index = (($weekIndex % $count) + $count) % $count;

        return $this->schedule->weeks[$index];
    }

    private static function weekdayOffset(Weekday $weekday): int
    {
        return match ($weekday) {
            Weekday::Monday => 0,
            Weekday::Tuesday => 1,
            Weekday::Wednesday => 2,
            Weekday::Thursday => 3,
            Weekday::Friday => 4,
            Weekday::Saturday => 5,
            Weekday::Sunday => 6,
        };
    }

    private static function exactMoment(
        LocalDate $date,
        int $minuteOfDay,
        DateTimeZone $timezone,
    ): ?\DateTimeImmutable {
        $moment = $date->momentAtMinute($minuteOfDay, $timezone);

        if ($moment->format('Y-m-d H:i') !== $date->expectedWallClock($minuteOfDay)) {
            return null;
        }

        return $moment;
    }
}
