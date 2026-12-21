<?php

declare(strict_types=1);

namespace Tests\Support\Fakes;

use App\Application\LearningDomains\Ports\DomainAccessPortInterface;

/**
 * Настраиваемый порт прав для тестов Application-слоя.
 */
final class FakeDomainAccessPort implements DomainAccessPortInterface
{
    /** @var array<int, list<string>> userId => роли */
    public array $roles = [];

    /**
     * Явная карта «смотрящий => управляемые владельцы».
     * null — без ограничений. Отсутствие ключа — «только сам смотрящий».
     *
     * @var array<int, list<int>|null>
     */
    public array $managedOwners = [];

    /** @var array<int, list<int>> parentId => дети */
    public array $children = [];

    /** @var array<int, list<int>> childId => родители */
    public array $parents = [];

    /** @var array<int, list<int>> studentId => домены, где есть запись */
    public array $enrolled = [];

    public function rolesOf(int $userId): array
    {
        return $this->roles[$userId] ?? [];
    }

    public function isAdmin(int $userId): bool
    {
        return in_array('admin', $this->rolesOf($userId), true);
    }

    public function isEducator(int $userId): bool
    {
        return array_intersect(
            $this->rolesOf($userId),
            ['teacher', 'methodologist', 'headteacher', 'admin'],
        ) !== [];
    }

    public function managedOwnerIds(int $actorId): ?array
    {
        if (array_key_exists($actorId, $this->managedOwners)) {
            return $this->managedOwners[$actorId];
        }

        return [$actorId];
    }

    public function canManageOwnedDomain(int $actorId, int $ownerId): bool
    {
        if ($actorId === $ownerId) {
            return true;
        }

        $managed = $this->managedOwnerIds($actorId);

        return $managed === null || in_array($ownerId, $managed, true);
    }

    public function parentIdsOf(int $userId): array
    {
        return $this->parents[$userId] ?? [];
    }

    public function childIdsOf(int $userId): array
    {
        return $this->children[$userId] ?? [];
    }

    public function enrolledDomainIds(array $studentIds): array
    {
        $result = [];

        foreach ($studentIds as $studentId) {
            foreach ($this->enrolled[$studentId] ?? [] as $domainId) {
                $result[$domainId] = $domainId;
            }
        }

        return array_values($result);
    }
}
