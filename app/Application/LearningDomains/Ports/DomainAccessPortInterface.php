<?php

declare(strict_types=1);

namespace App\Application\LearningDomains\Ports;

/**
 * Права и роли для операций с доменами обучения (docs/scheduler.md §2.3.1).
 *
 * Реализация читает Spatie-роли и граф user_relations. Application-слой
 * не знает о таблицах напрямую.
 */
interface DomainAccessPortInterface
{
    /**
     * Имена ролей пользователя (пустой список, если пользователя нет).
     *
     * @return list<string>
     */
    public function rolesOf(int $userId): array;

    public function isAdmin(int $userId): bool;

    /**
     * Может ли пользователь создавать/вести групповые домены:
     * учитель или его начальник по цепочке (methodologist/headteacher/admin).
     */
    public function isEducator(int $userId): bool;

    /**
     * Владельцы групповых доменов, которыми управляет пользователь:
     * он сам + подчинённые учителя по цепочке.
     *
     * null — без ограничений (admin).
     *
     * @return list<int>|null
     */
    public function managedOwnerIds(int $actorId): ?array;

    /**
     * Вправе ли пользователь управлять доменом, принадлежащим $ownerId.
     */
    public function canManageOwnedDomain(int $actorId, int $ownerId): bool;

    /**
     * Действующие родители пользователя.
     *
     * @return list<int>
     */
    public function parentIdsOf(int $userId): array;

    /**
     * Действующие дети-ученики родителя.
     *
     * @return list<int>
     */
    public function childIdsOf(int $userId): array;

    /**
     * Домены, в которые записаны ученики через активные записи на планы.
     *
     * @param list<int> $studentIds
     * @return list<int>
     */
    public function enrolledDomainIds(array $studentIds): array;
}
