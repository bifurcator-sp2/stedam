<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Queries;

use App\Application\Scheduling\DTOs\SchedulePlanningReport;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Services\DomainScheduleCalculator;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\Services\SchedulePlanner;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\Weekday;

/**
 * Отчёт о целях домена за период (docs/scheduler.md §2.5.8,
 * docs/scheduler-api-spec.md §4.6).
 *
 * Жёсткие ограничения должны быть выполнимы, иначе расчёт бросает
 * InvalidPlan. Этот отчёт проверяет только мягкие цели:
 *  - min_lessons_per_day (по дням недели);
 *  - полное заполнение доступных слотов при fill_mode = full.
 */
final readonly class GetScheduleGoalReportQuery
{
    public function __construct(
        private PlaneScheduleRepositoryInterface $plans,
        private DomainScheduleCalculator $calculator,
        private SchedulePlanner $schedulePlanner,
        private int $maxDays = 366,
    ) {}

    public function execute(
        LearnDomain $domain,
        LocalDate $dateFrom,
        LocalDate $dateTo,
    ): SchedulePlanningReport {
        if ($dateFrom->isAfter($dateTo)) {
            throw new InvalidScheduleConstraint('Report date_from must not be after date_to');
        }

        $days = [];
        for ($day = $dateFrom; !$day->isAfter($dateTo); $day = $day->addDays(1)) {
            $days[] = $day;
            if (count($days) > $this->maxDays) {
                throw new InvalidScheduleConstraint(
                    'Report period exceeds maximum of ' . $this->maxDays . ' days',
                );
            }
        }

        $domainId = $domain->id()?->value;
        if ($domainId === null) {
            throw new InvalidScheduleConstraint('Report requires a saved learn domain');
        }

        $timezone = $domain->timezone();
        $tz = $timezone->toDateTimeZone();
        $rules = $domain->rules();
        $schedules = $this->calculator->planAll($domain);

        /** @var array<string, int> $lessonsByDate */
        $lessonsByDate = [];
        /** @var array<string, array<int, true>> $occupiedStartsByDate */
        $occupiedStartsByDate = [];
        foreach ($schedules as $planned) {
            foreach ($planned->occurrences() as $occurrence) {
                $date = $occurrence->interval->start->setTimezone($tz)->format('Y-m-d');
                $lessonsByDate[$date] = ($lessonsByDate[$date] ?? 0) + 1;
                $occupiedStartsByDate[$date][$occurrence->interval->start->getTimestamp()] = true;
            }
        }

        $plans = $this->plans->listActiveByDomain($domain->id());
        $earliestPlanDate = null;
        foreach ($plans as $plan) {
            $planDate = LocalDate::fromDateTime($plan->dateFrom(), $tz);
            if ($earliestPlanDate === null || $planDate->isBefore($earliestPlanDate)) {
                $earliestPlanDate = $planDate;
            }
        }

        $hasMinGoal = false;
        foreach (Weekday::cases() as $weekday) {
            if ($rules->minLessonsPerDayFor($weekday) > 0) {
                $hasMinGoal = true;
                break;
            }
        }
        $fullGoal = $rules->fillMode() === 'full';

        $minFailures = [];
        $minFailedDays = 0;
        $minShortfall = 0;
        $fullFailures = [];
        $fullFailedDays = 0;
        $fullUnfilled = 0;

        foreach ($days as $day) {
            $available = $this->availableSlots($domain, $day, $earliestPlanDate);
            if ($available === []) {
                continue;
            }

            $lessons = $lessonsByDate[$day->value] ?? 0;
            $minTarget = $rules->minLessonsPerDayFor($day->weekday());
            if ($hasMinGoal && $minTarget > 0 && $lessons < $minTarget) {
                $minFailedDays++;
                $shortfall = $minTarget - $lessons;
                $minShortfall += $shortfall;
                if (count($minFailures) < 20) {
                    $minFailures[] = [
                        'date' => $day->value,
                        'weekday' => $day->weekday()->value,
                        'required' => $minTarget,
                        'actual' => $lessons,
                        'shortfall' => $shortfall,
                    ];
                }
            }

            if ($fullGoal) {
                $occupied = $occupiedStartsByDate[$day->value] ?? [];
                $filled = 0;
                foreach ($available as $timestamp) {
                    if (isset($occupied[$timestamp])) {
                        $filled++;
                    }
                }
                $availableCount = count($available);
                if ($filled < $availableCount) {
                    $fullFailedDays++;
                    $unfilled = $availableCount - $filled;
                    $fullUnfilled += $unfilled;
                    if (count($fullFailures) < 20) {
                        $fullFailures[] = [
                            'date' => $day->value,
                            'weekday' => $day->weekday()->value,
                            'available' => $availableCount,
                            'filled' => $filled,
                            'unfilled' => $unfilled,
                        ];
                    }
                }
            }
        }

        $goals = [];
        $messages = [];

        if ($hasMinGoal) {
            $met = $minFailedDays === 0;
            $goals['min_lessons_per_day'] = [
                'enabled' => true,
                'met' => $met,
                'failed_days' => $minFailedDays,
                'total_shortfall' => $minShortfall,
                'examples' => $minFailures,
            ];
            if (!$met) {
                $messages[] = "Минимум уроков в день не выполнен: дней {$minFailedDays}, дефицит {$minShortfall}.";
            }
        }

        if ($fullGoal) {
            $met = $fullFailedDays === 0;
            $goals['full_fill'] = [
                'enabled' => true,
                'met' => $met,
                'failed_days' => $fullFailedDays,
                'total_unfilled_slots' => $fullUnfilled,
                'examples' => $fullFailures,
            ];
            if (!$met) {
                $messages[] = "Полное заполнение не достигнуто: дней {$fullFailedDays}, свободных слотов {$fullUnfilled}.";
            }
        }

        $allMet = true;
        foreach ($goals as $goal) {
            if (!($goal['met'] ?? true)) {
                $allMet = false;
                break;
            }
        }

        return new SchedulePlanningReport(
            learnDomainId: $domainId,
            timezone: $timezone->value,
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            periodical: $rules->periodical()->enabled,
            ok: $allMet,
            goals: $goals,
            messages: $messages,
        );
    }

    /**
     * Доступные слоты домена на дату (без предметных ограничений), кроме
     * слотов, запрещённых матрицей сложности (max = 0).
     *
     * @return list<int> timestamp начала слота
     */
    private function availableSlots(
        LearnDomain $domain,
        LocalDate $day,
        ?LocalDate $cycleAnchor,
    ): array {
        $rules = $domain->rules();
        $slots = $this->schedulePlanner->slotsFor(
            date: $day,
            timezone: $domain->timezone(),
            rules: $rules->withoutSubjects(),
            planRules: PlanRules::none(),
            object: new PlanObject('domain', $domain->id()?->value ?? 0),
            occupied: [],
            cycleAnchor: $cycleAnchor,
        )->slots();

        $profile = $rules->difficultyProfile();
        $timestamps = [];
        foreach ($slots as $index => $slot) {
            if ($profile->isForbidden($day->weekday(), $index + 1)) {
                continue;
            }
            $timestamps[] = $slot->start->getTimestamp();
        }

        return $timestamps;
    }
}
