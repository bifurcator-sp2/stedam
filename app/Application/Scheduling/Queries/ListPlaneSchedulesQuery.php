<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Queries;

use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\LearningDomains\Services\DomainAccessService;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Shared\Pagination\PaginatedResult;
use App\Domain\LearningDomains\Exceptions\LearnDomainNotFound;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\Exceptions\ScheduleAccessDenied;

/**
 * Список активных планов домена для API (docs/scheduler.md §2.6, S9).
 *
 * Видимость домена определяет DomainAccessService: цепочка владельца
 * (управление) плюс ученики/родители через запись на план (чтение).
 */
final readonly class ListPlaneSchedulesQuery
{
    public function __construct(
        private PlaneScheduleRepositoryInterface $plans,
        private LearnDomainRepositoryInterface $domains,
        private DomainAccessService $domainAccess,
    ) {}

    /**
     * @return PaginatedResult<PlaneSchedule>
     */
    public function execute(
        UserId $actorId,
        LearnDomainId $domainId,
        int $page = 1,
        int $perPage = 20,
    ): PaginatedResult {
        $domain = $this->domains->findById($domainId)
            ?? throw LearnDomainNotFound::withId($domainId->value);

        if (!$this->domainAccess->canView($domain, $actorId)) {
            throw ScheduleAccessDenied::forDomain($domainId->value);
        }

        return $this->plans->paginateActiveByDomain(
            $domainId,
            max(1, $page),
            max(1, min($perPage, 100)),
        );
    }
}
