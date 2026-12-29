<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Services;

use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\ValueObjects\ScheduleOccurrence;
use App\Domain\Scheduling\ValueObjects\TimeInterval;
use LogicException;

/**
 * Преобразует рассчитанные вхождения планов в плоский список вхождений
 * с привязкой к плану/домену (docs/scheduler.md §2.5.5, §2.5.2).
 *
 * Нужен детектору пересечений: он работает с вхождениями ресурса и не
 * знает о репозиториях.
 */
final readonly class ScheduleOccurrenceCollector
{
    public function __construct(
        private LearnDomainRepositoryInterface $domains,
        private DomainScheduleCalculator $calculator,
    ) {}

    /**
     * @param list<PlaneSchedule> $plans
     * @return list<ScheduleOccurrence>
     */
    public function forPlans(array $plans): array
    {
        $result = [];

        foreach ($this->byPlan($plans) as $occurrences) {
            foreach ($occurrences as $occurrence) {
                $result[] = $occurrence;
            }
        }

        return $result;
    }

    /**
     * Вхождения по планам с группировкой по id плана.
     *
     * Если задано окно `$window`, планы вне окна не рассчитываются, а
     * вхождения пересекаются с окном и границами курса
     * [date_from, date_to]. Это одновременно ограничивает выдачу и
     * избавляет от бесполезного пересчёта завершённых/далёких курсов.
     *
     * @param list<PlaneSchedule> $plans
     * @return array<int, list<ScheduleOccurrence>> id плана => вхождения
     */
    public function byPlan(array $plans, ?TimeInterval $window = null): array
    {
        /** @var array<int, list<PlaneSchedule>> $byDomain */
        $byDomain = [];

        foreach ($plans as $plan) {
            if ($plan->isDeleted() || $plan->id() === null) {
                continue;
            }

            if ($window !== null && !$this->planTouchesWindow($plan, $window)) {
                continue;
            }

            $byDomain[$plan->learnDomainId()->value][] = $plan;
        }

        $result = [];

        foreach ($byDomain as $domainId => $domainPlans) {
            $domain = $this->domains->findById(new LearnDomainId($domainId));

            if ($domain === null) {
                continue;
            }

            $schedules = $this->calculator->planAll($domain);

            foreach ($domainPlans as $plan) {
                $planId = $plan->id()
                    ?? throw new LogicException('Saved plane schedule must have an id');
                $planned = $schedules[$planId->value] ?? null;

                if ($planned === null) {
                    continue;
                }

                $range = $window !== null ? $this->effectiveRange($plan, $window) : null;

                if ($window !== null && $range === null) {
                    continue;
                }

                $occurrences = [];

                foreach ($planned->occurrences() as $occurrence) {
                    $interval = $occurrence->interval;

                    if ($range !== null) {
                        $interval = $interval->clippedTo($range->start, $range->end);

                        if ($interval === null) {
                            continue;
                        }
                    }

                    $occurrences[] = new ScheduleOccurrence(
                        planeScheduleId: $planId->value,
                        learnDomainId: $domain->id()?->value
                            ?? throw new LogicException('Saved learn domain must have an id'),
                        lessonId: $occurrence->lessonId,
                        interval: $interval,
                    );
                }

                $result[$planId->value] = $occurrences;
            }
        }

        return $result;
    }

    private function planTouchesWindow(PlaneSchedule $plan, TimeInterval $window): bool
    {
        return $plan->dateTo()->getTimestamp() > $window->start->getTimestamp()
            && $plan->dateFrom()->getTimestamp() < $window->end->getTimestamp();
    }

    /**
     * Пересечение окна запроса с границами курса.
     */
    private function effectiveRange(PlaneSchedule $plan, TimeInterval $window): ?TimeInterval
    {
        $start = $plan->dateFrom()->getTimestamp() >= $window->start->getTimestamp()
            ? $plan->dateFrom()
            : $window->start;
        $end = $plan->dateTo()->getTimestamp() <= $window->end->getTimestamp()
            ? $plan->dateTo()
            : $window->end;

        return $end->getTimestamp() > $start->getTimestamp()
            ? new TimeInterval($start, $end)
            : null;
    }

    /**
     * Все вхождения активных планов домена.
     *
     * @return list<ScheduleOccurrence>
     */
    public function forDomain(LearnDomain $domain): array
    {
        $domainId = $domain->id()
            ?? throw new LogicException('Saved learn domain must have an id');

        $occurrences = [];

        foreach ($this->calculator->planAll($domain) as $planId => $planned) {
            foreach ($planned->occurrences() as $occurrence) {
                $occurrences[] = new ScheduleOccurrence(
                    planeScheduleId: $planId,
                    learnDomainId: $domainId->value,
                    lessonId: $occurrence->lessonId,
                    interval: $occurrence->interval,
                );
            }
        }

        return $occurrences;
    }
}
