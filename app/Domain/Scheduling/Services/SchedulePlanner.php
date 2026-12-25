<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\Services;

use App\Domain\LearningDomains\ValueObjects\Timezone;
use App\Domain\Scheduling\ValueObjects\AvailabilityMode;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\OccupiedSlot;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
use App\Domain\Scheduling\ValueObjects\SlotsForDay;
use App\Domain\Scheduling\ValueObjects\TimeInterval;
use App\Domain\Scheduling\ValueObjects\TimeWindow;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Планировщик расписания (docs/scheduler.md §2.5.1, §2.5.2).
 *
 * Для домена и локального дня определяет свободные часовые слоты:
 *   доступность домена (разрешающие правила — union, запреты — вычитание;
 *   базовый календарь — fallback и праздники) ∩ правила плана ∩ предметные окна;
 *   минус уже занятые интервалы; с учётом дневной ёмкости домена.
 *
 * Не учитывает прогресс учеников и не запрещает пересечения между
 * доменами — это предупреждения (этап 3).
 */
final class SchedulePlanner
{
    public function __construct(private readonly WorkingCalendar $calendar) {}

    /**
     * @param list<OccupiedSlot> $occupied уже занятые слоты домена (другие планы)
     */
    public function slotsFor(
        LocalDate $date,
        Timezone $timezone,
        ScheduleRules $rules,
        PlanRules $planRules,
        PlanObject $object,
        array $occupied = [],
        ?DateTimeImmutable $notBefore = null,
        ?LocalDate $cycleAnchor = null,
    ): SlotsForDay {
        $tz = $timezone->toDateTimeZone();
        $mode = $rules->availabilityMode();
        $legacyLessonSchedule = $mode === null
            ? $rules->legacyPeriodicLessonSchedule()
            : null;
        $isLessonGrid = $mode === AvailabilityMode::LessonsBreaks
            || $legacyLessonSchedule !== null;
        $splitWindows = $mode === AvailabilityMode::Windows
            || ($mode === null && !$rules->periodical()->enabled);
        $legacyHourly = $mode === null && !$splitWindows && !$isLessonGrid;
        $availability = $rules->availability();
        $isHoliday = in_array($date->value, $rules->holidays(), true)
            || in_array(substr($date->value, 5), $rules->holidays(), true);
        $explicitAllow = $availability->hasExplicitAllowFor($date);
        $lessonSlots = [];

        if ($isLessonGrid) {
            $lessonSchedule = $mode === AvailabilityMode::LessonsBreaks
                ? $rules->lessonSchedule()
                : $legacyLessonSchedule;
            $weekIndex = $this->weekIndex($date, $cycleAnchor);
            $lessonSlots = $lessonSchedule !== null
                && !$availability->isUnavailableDate($date)
                && !($isHoliday && !$explicitAllow)
                ? $lessonSchedule->slotsFor($date->weekday(), $weekIndex)
                : [];
            $windows = [];
        } else {
            $ruleWindows = $availability->windowsFor($date, $this->calendar->timeWindows());

            // Праздник закрыт, пока его не откроют явной датой/диапазоном/слотом;
            // обычная недельная доступность праздник не открывает.
            if ($isHoliday && !$explicitAllow) {
                $windows = [];
            } elseif ($ruleWindows === null) {
                // Разрешающих правил на дату нет — fallback на базовый календарь.
                $windows = $this->calendar->windowsForWeekday($date);
            } else {
                // Явные правила домена сами формируют доступность и могут
                // открывать дни/часы сверх базового календаря.
                $windows = $ruleWindows;
            }
        }

        $planWindows = $planRules->exceptions()->windowsFor($date);
        $subjects = $rules->matchingSubjects($object);
        $subjectWindows = [];

        if ($subjects !== []) {
            foreach ($subjects as $subject) {
                foreach ($subject->windowsForDate($date) as $window) {
                    $subjectWindows[] = $window;
                }
            }
        }

        // Запрещённые слоты конкретных дат всегда сильнее любого разрешения.
        $blockedWindows = $availability->unavailableWindowsFor($date);

        if ($isLessonGrid) {
            if ($planWindows !== null) {
                $lessonSlots = $this->intersectPreservingSlots($lessonSlots, $planWindows);
            }
            if ($subjects !== []) {
                $lessonSlots = $this->intersectPreservingSlots(
                    $lessonSlots,
                    TimeWindow::union($subjectWindows),
                );
            }
            if ($blockedWindows !== []) {
                $lessonSlots = $this->subtractPreservingSlots($lessonSlots, $blockedWindows);
            }
            $windows = $lessonSlots;
        } else {
            if ($planWindows !== null) {
                $windows = TimeWindow::intersectSets($windows, $planWindows);
            }
            if ($subjects !== []) {
                $windows = TimeWindow::intersectSets($windows, TimeWindow::union($subjectWindows));
            }
            if ($blockedWindows !== []) {
                $windows = TimeWindow::subtractSets($windows, $blockedWindows);
            }
        }

        if ($windows === []) {
            return new SlotsForDay([]);
        }

        $maxSlots = null;
        $remainingMinutes = null;
        $maxMinutes = $rules->maxMinutesPerDay();

        if ($maxMinutes !== null && $maxMinutes > 0) {
            $dayStart = $date->startOfDay($tz);
            $dayEnd = $date->endOfDay($tz);
            $occupiedMinutes = 0;

            foreach ($occupied as $occupiedSlot) {
                $interval = $occupiedSlot->interval;
                $clipped = $interval->clippedTo($dayStart, $dayEnd);
                if ($clipped !== null) {
                    $occupiedMinutes += $clipped->minutes();
                }
            }

            $remaining = $maxMinutes - $occupiedMinutes;

            if ($legacyHourly) {
                if ($remaining < 60) {
                    return new SlotsForDay([]);
                }
                $maxSlots = intdiv($remaining, 60);
            } else {
                if ($remaining < 30) {
                    return new SlotsForDay([]);
                }
                $remainingMinutes = $remaining;
            }
        }

        /** @var list<TimeWindow> $slotWindows */
        $slotWindows = [];
        if ($isLessonGrid) {
            $slotWindows = $windows;
        } elseif ($splitWindows) {
            foreach ($windows as $window) {
                foreach ($this->splitIntoLessonSlots($window) as $slotWindow) {
                    $slotWindows[] = $slotWindow;
                }
            }
        } else {
            foreach ($windows as $window) {
                for ($minute = $window->startMinute; $minute + 60 <= $window->endMinute; $minute += 60) {
                    $slotWindows[] = new TimeWindow($minute, $minute + 60);
                }
            }
        }

        $utc = new DateTimeZone('UTC');
        $slots = [];
        $usedMinutes = 0;

        foreach ($slotWindows as $window) {
            $start = $this->exactMoment($date, $window->startMinute, $tz);
            $end = $this->exactMoment($date, $window->endMinute, $tz);

            // Несуществующее локальное время (DST-провал) детерминированно
            // пропускаем: слот не помещается в локальное окно.
            if ($start === null || $end === null) {
                continue;
            }

            if ($notBefore !== null
                && $start->getTimestamp() < $notBefore->getTimestamp()
            ) {
                continue;
            }

            $slot = new TimeInterval(
                $start->setTimezone($utc),
                $end->setTimezone($utc),
            );

            if ($legacyHourly) {
                // Слот ровно часовой: на «осеннем» DST-переходе локальный
                // отрезок 02:00–03:00 длится два абсолютных часа — пропускаем,
                // чтобы один урок всегда занимал 60 минут.
                if ($slot->minutes() !== 60) {
                    continue;
                }
            }

            $busy = false;
            foreach ($occupied as $occupiedSlot) {
                if ($occupiedSlot->interval->overlaps($slot)) {
                    $busy = true;
                    break;
                }
            }

            if ($busy) {
                continue;
            }

            if ($remainingMinutes !== null) {
                if ($usedMinutes + $slot->minutes() > $remainingMinutes) {
                    continue;
                }
                $usedMinutes += $slot->minutes();
            }

            $slots[] = $slot;

            if ($maxSlots !== null && count($slots) >= $maxSlots) {
                return new SlotsForDay($slots);
            }
            if ($remainingMinutes !== null && $usedMinutes >= $remainingMinutes) {
                return new SlotsForDay($slots);
            }
        }

        return new SlotsForDay($slots);
    }

    /**
     * Делит окно на уроки длительностью от 30 до 60 минут:
     * количество уроков = floor(длина окна / 30).
     *
     * @return list<TimeWindow>
     */
    private function splitIntoLessonSlots(TimeWindow $window): array
    {
        $length = $window->endMinute - $window->startMinute;
        $count = intdiv($length, 30);

        if ($count < 1) {
            return [];
        }

        $base = intdiv($length, $count);
        $remainder = $length - $base * $count;
        $slots = [];
        $cursor = $window->startMinute;

        for ($index = 0; $index < $count; $index++) {
            $duration = $base + ($index < $remainder ? 1 : 0);
            $slots[] = new TimeWindow($cursor, $cursor + $duration);
            $cursor += $duration;
        }

        return $slots;
    }

    private function weekIndex(LocalDate $date, ?LocalDate $cycleAnchor): int
    {
        if ($cycleAnchor === null) {
            return 0;
        }

        return (int) floor($cycleAnchor->daysUntil($date) / 7);
    }

    /**
     * Пересечение каждого слота урока с разрешениями без склейки соседних
     * слотов (важно для расписания уроков/перерывов).
     *
     * @param list<TimeWindow> $slots
     * @param list<TimeWindow> $allowed
     * @return list<TimeWindow>
     */
    private function intersectPreservingSlots(array $slots, array $allowed): array
    {
        $result = [];

        foreach ($slots as $slot) {
            foreach ($allowed as $window) {
                $intersection = $slot->intersect($window);
                if ($intersection !== null) {
                    $result[] = $intersection;
                }
            }
        }

        return $result;
    }

    /**
     * Вычитание запретов из каждого слота без склейки соседних слотов.
     *
     * @param list<TimeWindow> $slots
     * @param list<TimeWindow> $blocked
     * @return list<TimeWindow>
     */
    private function subtractPreservingSlots(array $slots, array $blocked): array
    {
        $result = [];

        foreach ($slots as $slot) {
            foreach (TimeWindow::subtractSets([$slot], $blocked) as $piece) {
                $result[] = $piece;
            }
        }

        return $result;
    }

    public function isCalendarHoliday(LocalDate $date): bool
    {
        return $this->calendar->isHoliday($date);
    }

    public function calendarHolidayTitle(LocalDate $date): ?string
    {
        return $this->calendar->holidayTitle($date);
    }

    /**
     * Локальный момент N минут от начала даты, только если локальное
     * настенное время существует (не «съедено» переходом DST).
     */
    private function exactMoment(LocalDate $date, int $minuteOfDay, DateTimeZone $tz): ?DateTimeImmutable
    {
        $moment = $date->momentAtMinute($minuteOfDay, $tz);

        if ($moment->format('Y-m-d H:i') !== $date->expectedWallClock($minuteOfDay)) {
            return null;
        }

        return $moment;
    }
}
