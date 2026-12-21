<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Queries;

use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\LearningDomains\Services\DomainAccessService;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Domain\LearningDomains\Exceptions\LearnDomainNotFound;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\Exceptions\PlaneScheduleNotFound;
use App\Domain\Scheduling\Exceptions\ScheduleAccessDenied;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;

/**
 * Один активный план с проверкой видимости его домена
 * (docs/scheduler.md §2.3.1, §2.6, S9).
 */
final readonly class GetPlaneScheduleQuery
{
    public function __construct(
        private PlaneScheduleRepositoryInterface $plans,
        private LearnDomainRepositoryInterface $domains,
        private DomainAccessService $domainAccess,
    ) {}

    public function execute(UserId $actorId, PlaneScheduleId $planId): PlaneSchedule
    {
        $plan = $this->plans->findById($planId)
            ?? throw PlaneScheduleNotFound::withId($planId->value);

        $domain = $this->domains->findById($plan->learnDomainId())
            ?? throw LearnDomainNotFound::withId($plan->learnDomainId()->value);

        if (!$this->domainAccess->canView($domain, $actorId)) {
            throw ScheduleAccessDenied::forPlan($planId->value);
        }

        return $plan;
    }
}
