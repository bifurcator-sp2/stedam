<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Community\Actions\GetRelationsTypesAction;
use App\Application\Community\Actions\ListCommunityUsersAction;
use App\Application\Community\DTOs\RelationTypeSummary;
use App\Domain\Community\ValueObjects\UserId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * HTTP-слой домена Community.
 *
 * Правило как в CoursesController: контроллер только собирает VO из
 * аутентифицированного пользователя и вызывает Action; бизнес-логики нет.
 */
final readonly class CommunityController
{
    /**
     * GET /api/my-relations
     *
     * Список разделов связей текущего пользователя (RelationView) с
     * количеством людей в каждом. Значение `relation` строки подставляется
     * в GET /users как есть.
     */
    public function myRelations(Request $request, GetRelationsTypesAction $action): JsonResponse
    {
        $user = $request->user();

        $summaries = $action->execute(
            new UserId((int) $user->id),
            array_map('strval', $user->getRoleNames()->all()),
        );

        return response()->json([
            'data' => array_map(
                static fn (RelationTypeSummary $summary): array => $summary->toArray(),
                $summaries,
            ),
        ]);
    }

    /**
     * GET /api/users?search=&roles[]=&relation=&assign_for_course_id=&page=&per_page=
     *
     * Список пользователей. `relation` — функциональный взгляд относительно
     * текущего пользователя (RelationView): `?relation=studentsOfTeacher` —
     * мои ученики. roles[] требует наличия ВСЕХ перечисленных ролей и
     * комбинируется со связью: `?relation=studentsOfTeacher&roles[]=parent` —
     * мои ученики, которые при этом являются родителями.
     *
     * `assign_for_course_id` — валидный int > 0: из выдачи исключаются
     * пользователи, уже назначенные на этот курс (выбор учеников к
     * назначению). Невалидное значение игнорируется.
     */
    public function users(Request $request, ListCommunityUsersAction $action): JsonResponse
    {
        $user = $request->user();
        $page = max(1, $request->integer('page', 1));
        $perPage = max(1, min($request->integer('per_page', 20), 100));

        $result = $action->paginate(
            new UserId((int) $user->id),
            array_map('strval', $user->getRoleNames()->all()),
            $request->query(),
            $page,
            $perPage,
        );

        $items = array_map(
            static fn ($user): array => $user->toArray(),
            $result->items,
        );

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $result->page,
                'per_page' => $result->perPage,
                'has_more_pages' => $result->hasMorePages(),
                'from' => $items === [] ? null : ($result->page - 1) * $result->perPage + 1,
                'to' => $items === [] ? null : ($result->page - 1) * $result->perPage + count($items),
            ],
        ]);
    }
}
