<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Actions;

use App\Application\LearningDomains\Ports\DomainAccessPortInterface;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Scheduling\Ports\LearnSchedulePortInterface;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Shared\Clock;
use App\Application\Shared\TransactionManagerInterface;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\Exceptions\DomainTypeUnavailable;
use App\Domain\LearningDomains\Exceptions\LearnDomainNotFound;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\Exceptions\PlaneScheduleNotFound;
use App\Domain\Scheduling\Exceptions\ScheduleAccessDenied;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;

/**
 * Мягкое удаление учебного плана (docs/scheduler.md §2.3.2, §2.6).
 *
 * Управляют: владелец personal-плана; создатель группового плана и его
 * начальники по цепочке. План мягко удаляется, его ещё не начатые
 * scheduled-learns физически удаляются, начатые и завершённые остаются.
 * Записи учеников не удаляются — история.
 */
final readonly class DeletePlaneScheduleAction
{
    public function __construct(
        private PlaneScheduleRepositoryInterface $plans,
        private LearnDomainRepositoryInterface $domains,
        private DomainAccessPortInterface $access,
        private LearnSchedulePortInterface $learns,
        private AnalyzeUserScheduleConflictsAction $conflictAnalysis,
        private TransactionManagerInterface $transaction,
        private Clock $clock,
    ) {}

    /**
     * @return int число удалённых не начатых scheduled-learns
     */
    public function execute(UserId $actorId, PlaneScheduleId $planId): int
    {
        return $this->transaction->transactional(function () use (
            $actorId,
            $planId,
        ): int {
            $plan = $this->plans->findById($planId)
                ?? throw PlaneScheduleNotFound::withId($planId->value);
            $domain = $this->domains->findById($plan->learnDomainId())
                ?? throw LearnDomainNotFound::withId($plan->learnDomainId()->value);

            $this->assertCanManage($actorId, $plan, $domain);

            $now = $this->clock->now();

            $this->plans->save($plan->softDelete($now));
            $deleted = $this->learns->deleteUnstartedForPlan($planId);

            if ($domain->isPersonal()) {
                $this->conflictAnalysis->execute($domain->userId());
            }

            return $deleted;
        });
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
}
