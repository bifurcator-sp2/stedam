<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Actions;

use App\Application\LearningDomains\Ports\DomainAccessPortInterface;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Scheduling\DTOs\RescheduledPlan;
use App\Application\Scheduling\Ports\LearnSchedulePortInterface;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Services\DomainRescheduler;
use App\Application\Scheduling\Services\DomainScheduleCalculator;
use App\Application\Scheduling\Services\ScheduleConflictMonitor;
use App\Application\Scheduling\Services\ScheduleNotifier;
use App\Application\Shared\Clock;
use App\Application\Shared\TransactionManagerInterface;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\Exceptions\DomainTypeUnavailable;
use App\Domain\LearningDomains\Exceptions\LearnDomainNotFound;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\Exceptions\InvalidPlan;
use App\Domain\Scheduling\Exceptions\PlaneScheduleNotFound;
use App\Domain\Scheduling\Exceptions\ScheduleAccessDenied;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;
use DateTimeImmutable;

/**
 * Сдвиг date_from учебного плана (docs/scheduler.md §2.3.2, §2.5.5, S6).
 *
 * Разрешён только пока по плану нет ни одного начатого Learn
 * (in_progress/done/graded). После сдвига date_to пересчитывается, а
 * scheduled-не-начатые learns перепланируются; начатые/завершённые не
 * изменяются. Транзакция и уведомления — как у остальных изменений плана.
 */
final readonly class ShiftPlaneStartAction
{
    public function __construct(
        private PlaneScheduleRepositoryInterface $plans,
        private LearnDomainRepositoryInterface $domains,
        private DomainAccessPortInterface $access,
        private DomainScheduleCalculator $calculator,
        private DomainRescheduler $rescheduler,
        private LearnSchedulePortInterface $learns,
        private ScheduleNotifier $notifier,
        private ScheduleConflictMonitor $conflicts,
        private AnalyzeUserScheduleConflictsAction $conflictAnalysis,
        private TransactionManagerInterface $transaction,
        private Clock $clock,
    ) {}

    public function execute(
        UserId $actorId,
        PlaneScheduleId $planId,
        DateTimeImmutable $newDateFrom,
    ): PlaneSchedule {
        /** @var array{domain: LearnDomain, changed: list<int>} $result */
        $result = $this->transaction->transactional(function () use (
            $actorId,
            $planId,
            $newDateFrom,
        ): array {
            $plan = $this->plans->findById($planId)
                ?? throw PlaneScheduleNotFound::withId($planId->value);
            $domain = $this->domains->findById($plan->learnDomainId())
                ?? throw LearnDomainNotFound::withId($plan->learnDomainId()->value);

            $this->assertCanManage($actorId, $plan, $domain);
            $conflictsBefore = $this->conflicts->capture($domain);

            if ($this->learns->hasStartedLearns($planId)) {
                throw InvalidPlan::startedLearnsExist($planId->value);
            }

            $now = $this->clock->now();

            $draftDateTo = $newDateFrom->getTimestamp() >= $plan->dateTo()->getTimestamp()
                ? $newDateFrom->modify('+1 hour')
                : $plan->dateTo();
            $draft = $plan->shiftStart($newDateFrom, $draftDateTo, $now);

            $schedules = $this->calculator->planAll($domain, $draft);
            $planned = $schedules[$planId->value]
                ?? throw InvalidPlan::planNotFound($planId->value);
            $newDateTo = $planned->dateTo();

            if ($this->plans->hasOverlap(
                $plan->learnDomainId(),
                $plan->object(),
                $newDateFrom,
                $newDateTo,
                $planId,
            )) {
                throw InvalidPlan::overlappingSameObject(
                    $plan->learnDomainId()->value,
                    $plan->object()->object,
                    $plan->object()->objectId,
                );
            }

            $this->plans->save($plan->shiftStart($newDateFrom, $newDateTo, $now));

            $changed = $this->changedPlanIds($this->rescheduler->reschedule($domain));
            $this->conflicts->notifyNew($domain, $conflictsBefore);

            return ['domain' => $domain, 'changed' => $changed];
        });

        $this->notifyChanged($result['domain'], $result['changed']);

        if ($result['domain']->isPersonal()) {
            $this->conflictAnalysis->execute($result['domain']->userId());
        }

        return $this->plans->findById($planId)
            ?? throw PlaneScheduleNotFound::withId($planId->value);
    }

    private function assertCanManage(
        UserId $actorId,
        PlaneSchedule $plan,
        LearnDomain $domain,
    ): void {
        if ($domain->isPersonal()) {
            if (!$domain->userId()->equals($actorId)) {
                throw ScheduleAccessDenied::forPlan($plan->id()?->value ?? 0);
            }

            return;
        }

        if ($domain->isTeacherGroup()) {
            if (!$this->access->canManageOwnedDomain($actorId->value, $plan->userId()->value)) {
                throw ScheduleAccessDenied::forPlan($plan->id()?->value ?? 0);
            }

            return;
        }

        throw DomainTypeUnavailable::forType($domain->type()->value);
    }

    /**
     * @param list<RescheduledPlan> $results
     * @return list<int>
     */
    private function changedPlanIds(array $results): array
    {
        $ids = [];

        foreach ($results as $result) {
            if ($result->changed()) {
                $ids[] = $result->planeScheduleId->value;
            }
        }

        return $ids;
    }

    /**
     * @param list<int> $planIds
     */
    private function notifyChanged(LearnDomain $domain, array $planIds): void
    {
        $plans = [];

        foreach ($planIds as $planId) {
            $plan = $this->plans->findById(new PlaneScheduleId($planId));
            if ($plan !== null) {
                $plans[] = $plan;
            }
        }

        if ($plans !== []) {
            $this->notifier->notifyScheduleChanged($domain, $plans);
        }
    }
}
