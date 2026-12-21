<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Queries;

use App\Application\LearningDomains\Ports\DomainAccessPortInterface;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\LearningDomains\Services\DomainAccessService;
use App\Application\Scheduling\Actions\RecalculatePlanProgressAction;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Domain\LearningDomains\Exceptions\LearnDomainNotFound;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneScheduleUser;
use App\Domain\Scheduling\Exceptions\PlaneScheduleNotFound;
use App\Domain\Scheduling\Exceptions\ScheduleAccessDenied;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;

/**
 * Прогресс ученика по плану на основе learns (docs/scheduler.md §2.6).
 *
 * Прогресс хранится в plane_schedules_users, поэтому чтение считает его
 * заново по актуальным learns плана и возвращает запись. Доступ: сам
 * ученик, его родитель, управляющий домена/плана и admin; посторонний не
 * видит чужой прогресс даже в видимом ему домене.
 */
final readonly class GetPlanProgressQuery
{
    public function __construct(
        private RecalculatePlanProgressAction $recalculate,
        private PlaneScheduleRepositoryInterface $plans,
        private LearnDomainRepositoryInterface $domains,
        private DomainAccessService $domainAccess,
        private DomainAccessPortInterface $access,
    ) {}

    public function execute(
        UserId $actorId,
        PlaneScheduleId $planId,
        UserId $studentId,
    ): ?PlaneScheduleUser {
        $plan = $this->plans->findById($planId)
            ?? throw PlaneScheduleNotFound::withId($planId->value);

        $domain = $this->domains->findById($plan->learnDomainId())
            ?? throw LearnDomainNotFound::withId($plan->learnDomainId()->value);

        if (!$this->domainAccess->canView($domain, $actorId)) {
            throw ScheduleAccessDenied::forPlan($planId->value);
        }

        $allowed = $actorId->value === $studentId->value
            || $this->domainAccess->canManage($domain, $actorId)
            || $this->access->isAdmin($actorId->value)
            || in_array(
                $actorId->value,
                $this->access->parentIdsOf($studentId->value),
                true,
            );

        if (!$allowed) {
            throw ScheduleAccessDenied::forAction('view_plan_progress');
        }

        return $this->recalculate->execute($planId, $studentId);
    }
}
