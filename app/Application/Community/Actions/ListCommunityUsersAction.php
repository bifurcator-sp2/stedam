<?php

declare(strict_types=1);

namespace App\Application\Community\Actions;

use App\Application\Community\DTOs\UserListFilter;
use App\Application\Community\Ports\RelationsQueryInterface;
use App\Application\Shared\Pagination\PaginatedResult;
use App\Domain\Community\ValueObjects\RelationView;
use App\Domain\Community\ValueObjects\UserId;
use App\Domain\Community\ValueObjects\UserSummary;

/**
 * Люди из связей текущего пользователя — GET /users.
 *
 * Отбор по функциональному значению относительно текущего пользователя
 * задаётся одним ключом `relation` — значением RelationView:
 *
 *   ?relation=studentsOfTeacher        — мои ученики;
 *   ?relation=teachersOfStudent        — мои учителя;
 *   ?relation=childrenOfParent         — мои дети;
 *   ?relation=parentsOfChild           — мои родители;
 *   ?relation=teachersOfMethodologist  — учителя, где я методист;
 *   ?relation=methodologistsOfTeacher  — мои методисты;
 *   ?relation=methodologistsOfHeadteacher — методисты, где я завуч;
 *   ?relation=headteachersOfMethodologist — мои завучи.
 *
 *   — roles[]  — роли, которыми человек должен обладать одновременно;
 *   — search   — число → поиск по users.id; строка от 3 символов →
 *                полное совпадение по email, вхождения по ФИО;
 *   — assign_for_course_id — положительное целое: из выдачи убираются
 *                пользователи, уже назначенные на этот курс. Невалидное
 *                значение (не int, ≤ 0) игнорируется.
 *
 * Неизвестное значение relation или отсутствие у текущего пользователя
 * роли участия — пустой результат: запрос просит то, чего нет.
 */
final readonly class ListCommunityUsersAction
{
    /** Минимальная длина подстроки для текстового поиска (вхождения). */
    private const MIN_SEARCH_CHARS = 3;

    public function __construct(
        private RelationsQueryInterface $relations,
    ) {}

    /**
     * @param list<string> $viewerRoles роли текущего пользователя (Spatie)
     * @param array<string, mixed> $input query-параметры запроса
     * @return PaginatedResult<UserSummary>
     */
    public function paginate(UserId $viewerId, array $viewerRoles, array $input, int $page, int $perPage): PaginatedResult
    {
        $filter = self::buildFilter($input);

        // relation задан, но не распознан (старые relation=counterpart_role,
        // опечатки) — запрос просит то, чего нет: пустой список.
        if (self::hasRelationParam($input) && $filter->relation === null) {
            return new PaginatedResult([], 0, $page, $perPage);
        }

        if ($filter->relation !== null && ! in_array($filter->relation->viewerRole(), $viewerRoles, true)) {
            return new PaginatedResult([], 0, $page, $perPage);
        }

        return $this->relations->paginateCounterparts($viewerId->value, $viewerRoles, $filter, $page, $perPage);
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function buildFilter(array $input): UserListFilter
    {
        [$search, $searchById] = self::buildSearch($input['search'] ?? null);

        return new UserListFilter(
            search: $search,
            searchById: $searchById,
            relation: self::buildView($input['relation'] ?? null),
            roleNames: self::buildRoles($input['roles'] ?? null),
            assignForCourseId: self::buildCourseId($input['assign_for_course_id'] ?? null),
        );
    }

    /**
     * assign_for_course_id: только валидный int > 0 включает фильтр.
     * Всё остальное (null, строка «abc», 0, отрицательные) — фильтра нет.
     */
    private static function buildCourseId(mixed $raw): ?int
    {
        if (is_string($raw) && filter_var($raw, FILTER_VALIDATE_INT) !== false) {
            $raw = (int) $raw;
        }

        if (! is_int($raw) || $raw <= 0) {
            return null;
        }

        return $raw;
    }

    /**
     * Был ли в запросе параметр relation вообще (в том числе пустой).
     */
    private static function hasRelationParam(array $input): bool
    {
        return array_key_exists('relation', $input) && $input['relation'] !== null;
    }

    /**
     * Код взгляда из query-параметра. Неизвестный код (в том числе старые
     * relation=counterpart_role) даёт null — фильтр по связям не применяется.
     */
    private static function buildView(mixed $raw): ?RelationView
    {
        if (! is_string($raw)) {
            return null;
        }

        return RelationView::tryFrom(trim($raw));
    }

    /**
     * Поиск: пустая строка или строка короче 3 символов — «поиска нет».
     * «12» → поиск только по users.id; «ivan» → полное совпадение по email,
     * вхождения по ФИО.
     *
     * @return array{0: ?string, 1: bool}
     */
    private static function buildSearch(mixed $raw): array
    {
        if (is_int($raw)) {
            return [(string) max(0, $raw), true];
        }

        if (! is_string($raw)) {
            return [null, false];
        }

        $search = trim($raw);
        if ($search === '') {
            return [null, false];
        }

        if (filter_var($search, FILTER_VALIDATE_INT) !== false) {
            return [(string) (int) $search, true];
        }

        if (mb_strlen($search) < self::MIN_SEARCH_CHARS) {
            return [null, false];
        }

        return [$search, false];
    }

    /**
     * roles=['teacher','student'] (или строка "teacher,student") → имена ролей.
     *
     * @return list<string>
     */
    private static function buildRoles(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }

        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            fn ($name) => is_string($name) ? trim($name) : '',
            $raw,
        ))));
    }
}
