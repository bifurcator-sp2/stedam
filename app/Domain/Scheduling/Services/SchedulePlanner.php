<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\Services;

use App\Domain\LearningDomains\ValueObjects\Timezone;
use App\Domain\Scheduling\ValueObjects\LocalDate;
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
     * @param list<TimeInterval> $occupied уже занятые слоты домена (другие планы)
     */
    public function slotsFor(
        LocalDate $date,
        Timezone $timezone,
        ScheduleRules $rules,
        PlanRules $planRules,
        PlanObject $object,
        array $occupied = [],
        ?DateTimeImmutable $notBefore = null,
    ): SlotsForDay {
        $tz = $timezone->toDateTimeZone();

        $availability = $rules->availability();
        $ruleWindows = $availability->windowsFor($date, $this->calendar->timeWindows());
        $isHoliday = $this->calendar->isHoliday($date);
        $explicitAllow = $availability->hasExplicitAllowFor($date);

        // Праздник закрыт, пока его не откроют явной датой/диапазоном/слотом;
        // обычная недельная доступность праздник не открывает.
        if ($isHoliday && !$explicitAllow) {
            $windows = [];
        } elseif ($ruleWindows === null) {
            // Разрешающих правил на дату нет — fallback на базовый календарь.
            $windows = $this->calendar->windowsFor($date);
        } else {
            // Явные правила домена сами формируют доступность и могут
            // открывать дни/часы сверх базового календаря.
            $windows = $ruleWindows;
        }

        $planWindows = $planRules->availability()->windowsFor($date);
        if ($planWindows !== null) {
            $windows = TimeWindow::intersectSets($windows, $planWindows);
        }

        $subjects = $rules->matchingSubjects($object);

        if ($subjects !== []) {
            $subjectWindows = [];

            foreach ($subjects as $subject) {
                foreach ($subject->windowsForDate($date) as $window) {
                    $subjectWindows[] = $window;
                }
            }

            $windows = TimeWindow::intersectSets($windows, TimeWindow::union($subjectWindows));
        }

        // Запрещённые слоты конкретных дат всегда сильнее любого разрешения.
        $blockedWindows = $rules->availability()->unavailableWindowsFor($date);
        if ($blockedWindows !== []) {
            $windows = TimeWindow::subtractSets($windows, $blockedWindows);
        }

        if ($windows === []) {
            return new SlotsForDay([]);
        }

        $maxSlots = null;
        $maxMinutes = $rules->maxMinutesPerDay();

        if ($maxMinutes !== null) {
            $dayStart = $date->startOfDay($tz);
            $dayEnd = $date->endOfDay($tz);
            $occupiedMinutes = 0;

            foreach ($occupied as $interval) {
                $clipped = $interval->clippedTo($dayStart, $dayEnd);
                if ($clipped !== null) {
                    $occupiedMinutes += $clipped->minutes();
                }
            }

            $remaining = $maxMinutes - $occupiedMinutes;
            if ($remaining < 60) {
                return new SlotsForDay([]);
            }

            $maxSlots = intdiv($remaining, 60);
        }

        $utc = new DateTimeZone('UTC');
        $slots = [];

        foreach ($windows as $window) {
            for ($minute = $window->startMinute; $minute + 60 <= $window->endMinute; $minute += 60) {
                $start = $this->exactMoment($date, $minute, $tz);
                $end = $this->exactMoment($date, $minute + 60, $tz);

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

                // Слот ровно часовой: на «осеннем» DST-переходе локальный
                // отрезок 02:00–03:00 длится два абсолютных часа — пропускаем,
                // чтобы один урок всегда занимал 60 минут.
                if ($slot->minutes() !== 60) {
                    continue;
                }

                $busy = false;
                foreach ($occupied as $interval) {
                    if ($interval->overlaps($slot)) {
                        $busy = true;
                        break;
                    }
                }

                if ($busy) {
                    continue;
                }

                $slots[] = $slot;

                if ($maxSlots !== null && count($slots) >= $maxSlots) {
                    return new SlotsForDay($slots);
                }
            }
        }

        return new SlotsForDay($slots);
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
