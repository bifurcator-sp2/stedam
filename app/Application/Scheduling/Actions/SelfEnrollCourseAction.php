<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Actions;

use App\Application\LearningDomains\Actions\EnsurePersonalDomainAction;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use DateTimeImmutable;
use LogicException;

/**
 * Самостоятельная запись ученика на курс (docs/scheduler.md §2.5.6):
 * создаёт план в personal-домене; владелец автоматически записывается на
 * него (см. CreatePlaneScheduleAction).
 */
final readonly class SelfEnrollCourseAction
{
    public function __construct(
        private LearnDomainRepositoryInterface $domains,
        private EnsurePersonalDomainAction $ensurePersonalDomain,
        private CreatePlaneScheduleAction $createPlan,
    ) {}

    public function execute(
        UserId $userId,
        int $courseId,
        DateTimeImmutable $dateFrom,
        ?PlanRules $rules = null,
    ): PlaneSchedule {
        $domain = $this->domains->findPersonalByUser($userId)
            ?? $this->ensurePersonalDomain->execute($userId);

        $domainId = $domain->id()
            ?? throw new LogicException('Saved personal domain must have an id');

        return $this->createPlan->execute(
            actorId: $userId,
            domainId: $domainId,
            object: PlanObject::course($courseId),
            dateFrom: $dateFrom,
            rules: $rules,
        );
    }
}
