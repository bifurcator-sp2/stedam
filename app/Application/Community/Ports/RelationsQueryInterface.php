<?php

declare(strict_types=1);

namespace App\Application\Community\Ports;

use App\Application\Community\DTOs\UserListFilter;
use App\Application\Shared\Pagination\PaginatedResult;
use App\Domain\Community\ValueObjects\RelationView;
use App\Domain\Community\ValueObjects\UserSummary;

/**
 * Read-side контекста Community: агрегаты по графу user_relations.
 *
 * Реализация прячет физику чтения (таблица, активность связи, Spatie-роли,
 * индексы); Application получает готовые числа и сам решает, что показывать.
 *
 * «Действующая связь» во всех методах трактуется одинаково с остальными
 * читателями графа (EloquentContextResolver, EloquentCourseContextResolver):
 * active_to IS NULL или active_to > now().
 */
interface RelationsQueryInterface
{
    /**
     * Сколько действующих связей у каждого из взглядов RelationView.
     *
     * Взгляд берётся только если текущий пользователь обладает его
     * ролью участия (viewerRole); иначе count = 0. Учитываются роль
     * пользователя на другом конце ребра и (для парных взглядов)
     * роль владельца ребра — ровно те же условия, что в
     * paginateCounterparts, поэтому count совпадает с длиной списка.
     *
     * @param list<string> $viewerRoles роли текущего пользователя (Spatie)
     * @return array<string, int> RelationView::value => count
     */
    public function countsByView(int $userId, array $viewerRoles): array;

    /**
     * Постраничный список пользователей по фильтру Community (GET /users).
     *
     * Если задан взгляд relation — возвращаются уникальные пользователи
     * на другом конце ДЕЙСТВУЮЩЕЙ связи текущего пользователя этого
     * взгляда (`studentsOfTeacher` — «мои ученики»). Если текущий
     * пользователь не обладает ролью участия этого взгляда — пустой
     * результат. Без relation читаются пользователи напрямую по
     * search и ролям.
     *
     * roles в фильтре — пользователь обязан обладать ВСЕМИ ролями
     * одновременно; фильтр по связям и роли можно комбинировать
     * («мои ученики, имеющие роль parent»).
     *
     * Администраторы в общую выдачу не попадают, но явный filter->roleNames
     * отменяет это исключение: roles[]=teacher находит и аккаунт с
     * ролями admin+teacher (см. paginateCounterparts).
     *
     * @param list<string> $viewerRoles роли текущего пользователя (Spatie)
     * @return PaginatedResult<UserSummary>
     */
    public function paginateCounterparts(int $userId, array $viewerRoles, UserListFilter $filter, int $page, int $perPage): PaginatedResult;
}
