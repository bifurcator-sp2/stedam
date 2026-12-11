<?php

declare(strict_types=1);

namespace App\Infrastructure\Community\Persistence;

use App\Application\Community\DTOs\UserListFilter;
use App\Application\Community\Ports\RelationsQueryInterface;
use App\Application\Shared\Pagination\PaginatedResult;
use App\Domain\Community\ValueObjects\RelationView;
use App\Domain\Community\ValueObjects\UserSummary;
use App\Infrastructure\Persistence\Queries\ActiveUserRelation;
use App\Models\CourseAssignment;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Чтение агрегатов графа user_relations на PostgreSQL.
 *
 * Выборка по каждому взгляду опирается на индекс
 * user_relations_parent_relation_idx / user_relations_child_relation_idx;
 * роль человека на другом конце ребра проверяется подзапросом IN по
 * model_has_roles, поэтому дубли строк не появляются.
 *
 * Активность связи — общий скауп ActiveUserRelation: счётчики в профиле
 * совпадают со scope прохождений и контекстом курсов.
 */
final readonly class EloquentRelationsQuery implements RelationsQueryInterface
{
    /**
     * @param list<string> $viewerRoles
     */
    public function countsByView(int $userId, array $viewerRoles): array
    {
        $counts = [];

        foreach (RelationView::ordered() as $view) {
            $counts[$view->value] = in_array($view->viewerRole(), $viewerRoles, true)
                ? $this->edges($userId, $view)->count()
                : 0;
        }

        return $counts;
    }

    /**
     * Действующие рёбра текущего пользователя, подходящие под взгляд:
     * моя сторона участия, тип связи и роль человека на другом конце
     * (чтобы, например, «мои ученики» не включали людей без роли ученика).
     *
     * Моя сторона при outgoing — parent_user_id, при incoming — child_user_id;
     * другой конец ребра — наоборот.
     */
    private function edges(int $userId, RelationView $view): Builder
    {
        $outgoing = $view->direction()->isOutgoing();
        $selfColumn = $outgoing ? 'parent_user_id' : 'child_user_id';
        $otherColumn = $outgoing ? 'child_user_id' : 'parent_user_id';

        $edges = ActiveUserRelation::apply(
            DB::table('user_relations')->where($selfColumn, $userId),
        )->where('relation', $view->relation()->value);

        $this->whereRole($edges, $otherColumn, $view->counterpartRole());

        return $edges;
    }

    /**
     * Люди из связей пользователя.
     *
     * Один запрос с IN (подзапрос по user_relations), поэтому связи
     * фильтруются по индексам parent_user_id/child_user_id + relation,
     * а дедупликация и пагинация — по users.
     *
     * Если задан взгляд relation — выборка берётся из людей на другом конце
     * действующих связей этого взгляда; иначе читаются пользователи
     * напрямую (с фильтрами search/roles). Взгляд без роли участия у
     * текущего пользователя всегда даёт пустой список.
     *
     * @param list<string> $viewerRoles
     */
    public function paginateCounterparts(int $userId, array $viewerRoles, UserListFilter $filter, int $page, int $perPage): PaginatedResult
    {
        $perPage = max(1, min($perPage, 100));
        $page = max(1, $page);

        if ($filter->relation !== null && ! in_array($filter->relation->viewerRole(), $viewerRoles, true)) {
            return new PaginatedResult([], 0, $page, $perPage);
        }

        $query = User::query()
            ->with(['userData.country']);

        // Администраторы в общие списки пользователей не попадают, но
        // явный фильтр по ролям важнее: если вызывающая сторона сама
        // просит roles[]=teacher, аккаунт с ролями admin+teacher должен
        // находиться. Иначе исключение админов молча перекрывало бы
        // запрошенную роль (и roles[]=admin всегда давал бы пусто).
        if ($filter->roleNames === []) {
            $query->whereDoesntHave('roles', fn ($q) => $q->where('name', 'admin'));
        }

        if ($filter->relation !== null) {
            $view = $filter->relation;
            $otherColumn = $view->direction()->isOutgoing() ? 'child_user_id' : 'parent_user_id';

            $query->whereIn('users.id', $this->edges($userId, $view)->select($otherColumn));
        }

        $this->applySearch($query, $filter);

        // Человек должен обладать ВСЕМИ указанными ролями.
        foreach ($filter->roleNames as $roleName) {
            $query->whereHas('roles', fn ($q) => $q->where('name', $roleName));
        }

        // Уже назначенные на курс исключаются (выбор учеников к назначению).
        if ($filter->assignForCourseId !== null) {
            $query->whereNotIn('users.id', CourseAssignment::query()
                ->where('course_id', $filter->assignForCourseId)
                ->select('student_id'));
        }

        $rows = $query->orderByDesc('users.id')->forPage($page, $perPage + 1)->get();
        $hasMore = $rows->count() > $perPage;
        $items = $rows->take($perPage)->map(self::toSummary(...))->values()->all();

        $seen = ($page - 1) * $perPage + count($items);

        return new PaginatedResult(
            items: $items,
            total: $seen + ($hasMore ? 1 : 0),
            page: $page,
            perPage: $perPage,
        );
    }

    /**
     * Роль участника ребра проверяется через его Spatie-роли (model_has_roles
     * без фильтра по guard/team): роль должна быть у человека в users.roles.
     */
    private function whereRole(Builder $edges, string $otherColumn, string $roleName): void
    {
        $edges->whereIn(
            $otherColumn,
            DB::table('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('roles.name', $roleName)
                ->select('model_has_roles.model_id'),
        );
    }

    /**
     * Поиск по id / email / ФИО — как в общем списке пользователей.
     *
     * Email ищется ТОЛЬКО ПОЛНЫМ совпадением (без учёта регистра): иначе
     * «bifurcator@yandex.ru» находил бы и похожие адреса. ФИО — по-прежнему
     * вхождения. Выражение lower(email) = ? совпадает с GIN-индексом
     * users_email_trgm_idx и использует его.
     *
     * @param \Illuminate\Database\Eloquent\Builder<User> $query
     */
    private function applySearch($query, UserListFilter $filter): void
    {
        if ($filter->search === null) {
            return;
        }

        if ($filter->searchById) {
            $query->where('users.id', (int) $filter->search);

            return;
        }

        $search = mb_strtolower($filter->search);
        $like = self::escapeLike($search);

        $query->where(function ($q) use ($search, $like) {
            $q->whereRaw('lower(users.email) = ?', [$search])
                ->orWhereHas('userData', function ($data) use ($like) {
                    $data->whereRaw('lower(user_data.first_name) like ?', ["%{$like}%"])
                        ->orWhereRaw('lower(user_data.last_name) like ?', ["%{$like}%"])
                        ->orWhereRaw('lower(user_data.middle_name) like ?', ["%{$like}%"]);
                });
        });
    }

    /**
     * @param User $user
     */
    private static function toSummary(User $user): UserSummary
    {
        $data = $user->userData;
        $country = $data?->country;

        return new UserSummary(
            id: (int) $user->id,
            firstName: $data?->first_name,
            lastName: $data?->last_name,
            middleName: $data?->middle_name,
            countryId: $country?->id,
            countryName: $country?->name,
        );
    }

    /**
     * Экранирование спецсимволов LIKE (\, %, _), чтобы «%» в поиске
     * не превращался в шаблон «любая подстрока».
     */
    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
