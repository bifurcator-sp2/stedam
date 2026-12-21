<?php

declare(strict_types=1);

namespace App\Infrastructure\LearningDomains\Persistence;

use App\Application\LearningDomains\Ports\DomainAccessPortInterface;
use App\Application\Learn\Context\RelationType;
use App\Infrastructure\Persistence\Queries\ActiveUserRelation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Доступ к доменам поверх Spatie-ролей и графа user_relations.
 *
 * Цепочка начальников: headteacher → methodologist → teacher.
 * Владелец группового домена — учитель; управляют им сам учитель и его
 * начальники по цепочке.
 */
final class EloquentDomainAccessPort implements DomainAccessPortInterface
{
    /** Роли, которые считаются «обучающими» (создают/ведут групповые домены). */
    private const EDUCATOR_ROLES = ['teacher', 'methodologist', 'headteacher', 'admin'];

    public function rolesOf(int $userId): array
    {
        $user = User::query()->find($userId);

        return $user === null ? [] : $user->getRoleNames()->all();
    }

    public function isAdmin(int $userId): bool
    {
        return in_array('admin', $this->rolesOf($userId), true);
    }

    public function isEducator(int $userId): bool
    {
        return array_intersect($this->rolesOf($userId), self::EDUCATOR_ROLES) !== [];
    }

    public function managedOwnerIds(int $actorId): ?array
    {
        $roles = $this->rolesOf($actorId);

        if (in_array('admin', $roles, true)) {
            return null;
        }

        $owners = [$actorId => $actorId];

        // Методист управляет доменами своих учителей.
        if (in_array('methodologist', $roles, true)) {
            foreach ($this->directChildren($actorId, RelationType::Methodologist) as $teacherId) {
                $owners[$teacherId] = $teacherId;
            }
        }

        // Завуч — доменами методистов и их учителей.
        if (in_array('headteacher', $roles, true)) {
            foreach ($this->directChildren($actorId, RelationType::Headteacher) as $methodologistId) {
                $owners[$methodologistId] = $methodologistId;

                foreach ($this->directChildren($methodologistId, RelationType::Methodologist) as $teacherId) {
                    $owners[$teacherId] = $teacherId;
                }
            }
        }

        return array_values($owners);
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
        return ActiveUserRelation::apply(
            DB::table('user_relations')
                ->where('child_user_id', $userId)
                ->where('relation', RelationType::Parent->value),
        )
            ->pluck('parent_user_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    public function childIdsOf(int $userId): array
    {
        return ActiveUserRelation::apply(
            DB::table('user_relations')
                ->where('parent_user_id', $userId)
                ->where('relation', RelationType::Parent->value),
        )
            ->pluck('child_user_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    public function enrolledDomainIds(array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }

        return DB::table('plane_schedules_users as psu')
            ->join('plane_schedules as ps', 'ps.id', '=', 'psu.plane_schedule_id')
            ->whereIn('psu.user_id', $studentIds)
            ->whereNull('psu.deleted_at')
            ->whereNull('ps.deleted_at')
            ->distinct()
            ->pluck('ps.learn_domain_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Прямые подчинённые по ребру заданного типа (действующие связи).
     *
     * @return list<int>
     */
    private function directChildren(int $parentId, RelationType $relation): array
    {
        return ActiveUserRelation::apply(
            DB::table('user_relations')
                ->where('parent_user_id', $parentId)
                ->where('relation', $relation->value),
        )
            ->pluck('child_user_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }
}
