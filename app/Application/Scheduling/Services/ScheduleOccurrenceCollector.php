<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Services;

use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\Scheduling\ValueObjects\ScheduleOccurrence;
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
     * @param list<\App\Domain\Scheduling\Entities\PlaneSchedule> $plans
     * @return list<ScheduleOccurrence>
     */
    public function forPlans(array $plans): array
    {
        /** @var array<int, list<\App\Domain\Scheduling\Entities\PlaneSchedule>> $byDomain */
        $byDomain = [];

        foreach ($plans as $plan) {
            if ($plan->isDeleted()) {
                continue;
            }
            $byDomain[$plan->learnDomainId()->value][] = $plan;
        }

        $occurrences = [];

        foreach ($byDomain as $domainId => $domainPlans) {
            $domain = $this->domains->findById(
                new \App\Domain\LearningDomains\ValueObjects\LearnDomainId($domainId),
            );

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

                foreach ($planned->occurrences() as $occurrence) {
                    $occurrences[] = new ScheduleOccurrence(
                        planeScheduleId: $planId->value,
                        learnDomainId: $domain->id()?->value
                            ?? throw new LogicException('Saved learn domain must have an id'),
                        lessonId: $occurrence->lessonId,
                        interval: $occurrence->interval,
                    );
                }
            }
        }

        return $occurrences;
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
