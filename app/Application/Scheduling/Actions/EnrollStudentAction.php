<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Actions;

use App\Application\LearningDomains\Ports\DomainAccessPortInterface;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Services\ScheduleConflictMonitor;
use App\Application\Scheduling\Services\StudentEnrollmentService;
use App\Application\Shared\TransactionManagerInterface;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\LearningDomains\Exceptions\LearnDomainNotFound;
use App\Domain\Scheduling\Entities\PlaneScheduleUser;
use App\Domain\Scheduling\Exceptions\PlaneScheduleNotFound;
use App\Domain\Scheduling\Exceptions\ScheduleAccessDenied;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;

/**
 * Запись ученика на существующий план (docs/scheduler.md §2.3.3, §2.6).
 *
 * Групповым планом управляют создатель и его начальники по цепочке;
 * в personal-домене записать можно только владельца и только ему самому.
 */
final readonly class EnrollStudentAction
{
    public function __construct(
        private PlaneScheduleRepositoryInterface $plans,
        private LearnDomainRepositoryInterface $domains,
        private DomainAccessPortInterface $access,
        private StudentEnrollmentService $enrollments,
        private ScheduleConflictMonitor $conflicts,
        private TransactionManagerInterface $transaction,
    ) {}

    public function execute(
        UserId $actorId,
        PlaneScheduleId $planId,
        UserId $studentId,
    ): PlaneScheduleUser {
        $plan = $this->plans->findById($planId)
            ?? throw PlaneScheduleNotFound::withId($planId->value);

        $domain = $this->domains->findById($plan->learnDomainId())
            ?? throw LearnDomainNotFound::withId($plan->learnDomainId()->value);

        if ($domain->isPersonal()) {
            if (!$domain->userId()->equals($actorId) || !$domain->userId()->equals($studentId)) {
                throw ScheduleAccessDenied::forPlan($planId->value);
            }
        } elseif (!$this->access->canManageOwnedDomain($actorId->value, $plan->userId()->value)) {
            throw ScheduleAccessDenied::forPlan($planId->value);
        }

        return $this->transaction->transactional(function () use (
            $plan,
            $studentId,
            $actorId,
            $domain,
        ): PlaneScheduleUser {
            $conflictsBefore = $this->conflicts->capture($domain);
            $enrollment = $this->enrollments->enroll($plan, $studentId, $actorId);
            $this->conflicts->notifyNew($domain, $conflictsBefore);

            return $enrollment;
        });
    }
}
