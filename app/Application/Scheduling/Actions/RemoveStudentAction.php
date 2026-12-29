<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Actions;

use App\Application\LearningDomains\Ports\DomainAccessPortInterface;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Scheduling\Ports\LearnSchedulePortInterface;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Ports\PlaneScheduleUserRepositoryInterface;
use App\Application\Shared\Clock;
use App\Application\Shared\TransactionManagerInterface;
use App\Domain\Learn\ValueObjects\UserId as LearnUserId;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\Exceptions\LearnDomainNotFound;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\Exceptions\PlaneScheduleNotFound;
use App\Domain\Scheduling\Exceptions\PlaneScheduleUserNotFound;
use App\Domain\Scheduling\Exceptions\ScheduleAccessDenied;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;
use DateTimeImmutable;

/**
 * Снятие записи ученика с плана (docs/scheduler.md §2.3.3, §2.5.4, S5/S6).
 *
 * Запись мягко удаляется; новые learns не создаются. Будущие scheduled
 * learns, которые ученик не начал, архивируются; начатые и завершённые
 * остаются без изменений.
 */
final readonly class RemoveStudentAction
{
    public function __construct(
        private PlaneScheduleRepositoryInterface $plans,
        private LearnDomainRepositoryInterface $domains,
        private PlaneScheduleUserRepositoryInterface $enrollments,
        private DomainAccessPortInterface $access,
        private LearnSchedulePortInterface $learns,
        private AnalyzeUserScheduleConflictsAction $conflictAnalysis,
        private TransactionManagerInterface $transaction,
        private Clock $clock,
    ) {}

    /**
     * @return int число архивированных будущих scheduled learns
     */
    public function execute(
        UserId $actorId,
        PlaneScheduleId $planId,
        UserId $studentId,
    ): int {
        return $this->transaction->transactional(function () use (
            $actorId,
            $planId,
            $studentId,
        ): int {
            $plan = $this->plans->findById($planId)
                ?? throw PlaneScheduleNotFound::withId($planId->value);
            $domain = $this->domains->findById($plan->learnDomainId())
                ?? throw LearnDomainNotFound::withId($plan->learnDomainId()->value);

            $this->assertCanRemove($actorId, $plan, $domain, $studentId);

            $enrollment = $this->enrollments->findActive($planId, $studentId)
                ?? throw PlaneScheduleUserNotFound::withId($planId->value);

            $now = $this->clock->now();

            $this->enrollments->save($enrollment->withdraw($now));
            $archived = $this->learns->archiveFutureScheduledForUser(
                $planId,
                new LearnUserId($studentId->value),
                $now,
            );

            if ($domain->isPersonal()) {
                $this->conflictAnalysis->execute($domain->userId());
            }

            return $archived;
        });
    }

    private function assertCanRemove(
        UserId $actorId,
        PlaneSchedule $plan,
        LearnDomain $domain,
        UserId $studentId,
    ): void {
        if ($domain->isPersonal()) {
            if (!$domain->userId()->equals($actorId) || !$studentId->equals($actorId)) {
                throw ScheduleAccessDenied::forPlan($plan->id()?->value ?? 0);
            }

            return;
        }

        if (!$this->access->canManageOwnedDomain($actorId->value, $plan->userId()->value)) {
            throw ScheduleAccessDenied::forPlan($plan->id()?->value ?? 0);
        }
    }
}
