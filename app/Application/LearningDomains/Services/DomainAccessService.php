<?php

declare(strict_types=1);

namespace App\Application\LearningDomains\Services;

use App\Application\LearningDomains\Ports\DomainAccessPortInterface;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\ValueObjects\UserId;

/**
 * Права видимости и управления доменом (docs/scheduler.md §2.3.1, §2.5.6).
 *
 * Видимость:
 *  - personal — владелец, его родители, admin; только чтение;
 *  - group — владелец и его начальники по цепочке (управление), а также
 *    ученики/родители, имеющие активную запись на план домена (чтение).
 * Управление personal — только владелец; групповым — цепочка владельца.
 */
final readonly class DomainAccessService
{
    public function __construct(
        private DomainAccessPortInterface $access,
    ) {}

    public function canView(LearnDomain $domain, UserId $actorId): bool
    {
        if ($domain->isPersonal()) {
            $ownerId = $domain->userId()->value;

            if ($actorId->value === $ownerId) {
                return true;
            }

            if ($this->access->isAdmin($actorId->value)) {
                return true;
            }

            return in_array(
                $actorId->value,
                $this->access->parentIdsOf($ownerId),
                true,
            );
        }

        if ($this->access->isAdmin($actorId->value)) {
            return true;
        }

        if ($this->access->canManageOwnedDomain($actorId->value, $domain->userId()->value)) {
            return true;
        }

        $domainId = $domain->id()?->value;

        if ($domainId === null) {
            return false;
        }

        return in_array($domainId, $this->enrolledDomainIds($actorId), true);
    }

    public function canManage(LearnDomain $domain, UserId $actorId): bool
    {
        if ($domain->isPersonal()) {
            return $domain->userId()->equals($actorId);
        }

        if ($domain->isTeacherGroup()) {
            return $this->access->canManageOwnedDomain(
                $actorId->value,
                $domain->userId()->value,
            );
        }

        // group.organization — до появления Organization (S10).
        return false;
    }

    /**
     * Домены, видимые через активные записи самого пользователя и его детей.
     *
     * @return list<int>
     */
    private function enrolledDomainIds(UserId $actorId): array
    {
        $roles = $this->access->rolesOf($actorId->value);

        $studentIds = [];

        if (in_array('student', $roles, true)) {
            $studentIds[] = $actorId->value;
        }

        if (in_array('parent', $roles, true)) {
            foreach ($this->access->childIdsOf($actorId->value) as $childId) {
                $studentIds[$childId] = $childId;
            }
        }

        if ($studentIds === []) {
            return [];
        }

        return $this->access->enrolledDomainIds(array_values($studentIds));
    }
}
