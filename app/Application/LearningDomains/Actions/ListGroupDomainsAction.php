<?php

declare(strict_types=1);

namespace App\Application\LearningDomains\Actions;

use App\Application\LearningDomains\Ports\DomainAccessPortInterface;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Shared\Pagination\PaginatedResult;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\ValueObjects\UserId;

/**
 * Листинг групповых доменов с поиском и пагинацией (docs/scheduler.md
 * §2.3.1, §2.6).
 *
 * Видимость:
 *  - обучающие (teacher/methodologist/headteacher/admin) — домены, которыми
 *    они владеют или управляют по цепочке; admin — все;
 *  - ученик — домены, в которые он записан активной записью на план;
 *  - родитель — то же для своих детей;
 *  - остальные — пусто.
 */
final readonly class ListGroupDomainsAction
{
    public function __construct(
        private LearnDomainRepositoryInterface $domains,
        private DomainAccessPortInterface $access,
    ) {}

    /**
     * @return PaginatedResult<LearnDomain>
     */
    public function execute(
        UserId $actorId,
        ?string $search = null,
        int $page = 1,
        int $perPage = 20,
    ): PaginatedResult {
        $page = max(1, $page);
        $perPage = max(1, min($perPage, 100));

        $roles = $this->access->rolesOf($actorId->value);
        $all = $this->access->isAdmin($actorId->value);
        $ownerIds = $all ? [] : ($this->access->managedOwnerIds($actorId->value) ?? []);

        $studentIds = [];
        if (in_array('student', $roles, true)) {
            $studentIds[] = $actorId->value;
        }
        if (in_array('parent', $roles, true)) {
            foreach ($this->access->childIdsOf($actorId->value) as $childId) {
                $studentIds[$childId] = $childId;
            }
        }

        $enrolledDomainIds = $studentIds === []
            ? []
            : $this->access->enrolledDomainIds(array_values($studentIds));

        if (!$all && $ownerIds === [] && $enrolledDomainIds === []) {
            return new PaginatedResult([], 0, $page, $perPage);
        }

        return $this->domains->paginateGroupDomains(
            all: $all,
            ownerIds: $ownerIds,
            enrolledDomainIds: $enrolledDomainIds,
            search: $search,
            page: $page,
            perPage: $perPage,
        );
    }
}
