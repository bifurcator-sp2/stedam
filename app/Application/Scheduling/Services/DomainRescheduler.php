<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Services;

use App\Application\Scheduling\DTOs\RescheduledPlan;
use App\Application\Scheduling\Ports\LearnSchedulePortInterface;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Shared\Clock;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;
use App\Domain\Scheduling\ValueObjects\PlannedLesson;
use App\Domain\Scheduling\ValueObjects\PlannedSchedule;
use DateTimeImmutable;
use LogicException;

/**
 * Перепланирование домена после изменения плана/правил плана/правил домена
 * (docs/scheduler.md §2.5.5, S6).
 *
 *  - пересчитывает вхождения всех активных планов в порядке id;
 *  - обновляет date_to каждого плана, если он изменился;
 *  - переносит только scheduled-прохождения, которые ученик ещё не начал;
 *    in_progress/done/graded не изменяются;
 *  - возвращает список затронутых планов для уведомлений.
 */
final readonly class DomainRescheduler
{
    public function __construct(
        private PlaneScheduleRepositoryInterface $plans,
        private DomainScheduleCalculator $calculator,
        private LearnSchedulePortInterface $learns,
        private Clock $clock,
    ) {}

    /**
     * @return list<RescheduledPlan>
     */
    public function reschedule(LearnDomain $domain): array
    {
        $domainId = $domain->id()
            ?? throw new LogicException('Saved learn domain must have an id');

        $now = $this->clock->now();
        $schedules = $this->calculator->planAll($domain);
        $results = [];

        foreach ($this->plans->listActiveByDomain($domainId) as $plan) {
            $planId = $plan->id()
                ?? throw new LogicException('Saved plane schedule must have an id');
            $planned = $schedules[$planId->value]
                ?? throw new LogicException('Planned schedule for plan not found');

            $dateToChanged = false;
            if ($plan->dateTo()->getTimestamp() !== $planned->dateTo()->getTimestamp()) {
                $plan = $this->plans->save($plan->changeDateTo($planned->dateTo(), $now));
                $dateToChanged = true;
            }

            $rescheduled = $this->rescheduleLearns($plan, $planned, $now);

            $results[] = new RescheduledPlan(
                planeScheduleId: $planId,
                dateToChanged: $dateToChanged,
                rescheduledLearns: $rescheduled,
            );
        }

        return $results;
    }

    private function rescheduleLearns(
        PlaneSchedule $plan,
        PlannedSchedule $planned,
        DateTimeImmutable $now,
    ): int {
        $planId = $plan->id()
            ?? throw new LogicException('Saved plane schedule must have an id');

        /** @var array<int, DateTimeImmutable> $startByLesson */
        $startByLesson = [];
        foreach ($planned->occurrences() as $occurrence) {
            /** @var PlannedLesson $occurrence */
            $startByLesson[$occurrence->lessonId] ??= $occurrence->interval->start;
        }

        $rescheduled = 0;

        foreach ($this->learns->listScheduledUnstarted($planId) as $learn) {
            $start = $startByLesson[$learn->lessonId()->value] ?? null;

            if ($start === null) {
                continue;
            }

            $current = $learn->scheduleDate()?->value;

            if ($current !== null && $current->getTimestamp() === $start->getTimestamp()) {
                continue;
            }

            $this->learns->rescheduleScheduled($learn, $start, $now);
            $rescheduled++;
        }

        return $rescheduled;
    }
}
