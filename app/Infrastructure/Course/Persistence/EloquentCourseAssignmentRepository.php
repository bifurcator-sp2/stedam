<?php

declare(strict_types=1);

namespace App\Infrastructure\Course\Persistence;

use App\Application\Course\Ports\CourseAssignmentRepositoryInterface;
use App\Application\Shared\Pagination\PaginatedResult;
use App\Domain\Course\Entities\CourseAssignment;
use App\Domain\Course\ValueObjects\CourseAssignmentId;
use App\Domain\Course\ValueObjects\CourseCompletion;
use App\Domain\Course\ValueObjects\CourseGrade;
use App\Domain\Course\ValueObjects\CourseId;
use App\Domain\Course\ValueObjects\UserId;
use App\Models\CourseAssignment as AssignmentModel;
use App\Models\User;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Eloquent-репозиторий назначений курса.
 *
 * @deprecated Legacy: новая подсистема планирования использует
 *             plane_schedules_users, записи таблицы course_assignments
 *             игнорируются (docs/scheduler.md §2.3.6). Репозиторий сохранён до
 *             этапа 4; API/UI пока работают со старой схемой.
 */
final readonly class EloquentCourseAssignmentRepository implements CourseAssignmentRepositoryInterface
{
    public function findById(CourseAssignmentId $id): ?CourseAssignment
    {
        $model = AssignmentModel::query()->find($id->value);

        return $model === null ? null : $this->toDomain($model);
    }

    public function findByCourseAndStudent(CourseId $courseId, UserId $studentId): ?CourseAssignment
    {
        $model = AssignmentModel::query()
            ->where('course_id', $courseId->value)
            ->where('student_id', $studentId->value)
            ->first();

        return $model === null ? null : $this->toDomain($model);
    }

    public function save(CourseAssignment $assignment): CourseAssignment
    {
        $id = $assignment->id();

        $model = $id === null
            ? new AssignmentModel()
            : AssignmentModel::query()->findOrFail($id->value);

        $model->course_id = $assignment->courseId()->value;
        $model->student_id = $assignment->studentId()->value;
        $model->assigned_by = $assignment->assignedBy()->value;
        $model->completion = $assignment->completion()->value;
        $model->grade = $assignment->grade()->value;

        if (!$model->exists) {
            $model->created_at = $assignment->createdAt();
        }

        $model->save();

        return $this->toDomain($model);
    }

    public function delete(CourseAssignmentId $id): void
    {
        AssignmentModel::query()->whereKey($id->value)->delete();
    }

    public function listByCourse(CourseId $courseId): array
    {
        return AssignmentModel::query()
            ->where('course_id', $courseId->value)
            ->get()
            ->map(fn (AssignmentModel $model) => $this->toDomain($model))
            ->all();
    }

    public function paginateByCourse(
        CourseId $courseId,
        ?string $search,
        bool $searchById,
        int $page,
        int $perPage,
    ): PaginatedResult {
        $perPage = max(1, min($perPage, 100));
        $page = max(1, $page);

        $query = AssignmentModel::query()->where('course_id', $courseId->value);

        // Поиск — ровно как в GET /users (Community): по id, полному email
        // или вхождениям в ФИО ученика. Email сравнивается на равенство,
        // подстрока в нём намеренно не матчится. Назначение строкой привязано
        // к users.id, поэтому фильтр по ученику — это EXISTS-подзапрос по
        // users (+ join user_data).
        $this->applySearch($query, $search, $searchById);

        // Ученик виден, только если его назначение ещё есть (внутренний JOIN
        // по users отсекает назначения удалённых пользователей).
        $rows = $query
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('users')->whereColumn('users.id', 'course_assignments.student_id'))
            ->orderByDesc('course_assignments.student_id')
            ->forPage($page, $perPage + 1)
            ->get();

        $hasMore = $rows->count() > $perPage;
        $items = $rows->take($perPage)->map(fn (AssignmentModel $model) => $this->toDomain($model))->values()->all();

        $seen = ($page - 1) * $perPage + count($items);

        return new PaginatedResult(
            items: $items,
            total: $seen + ($hasMore ? 1 : 0),
            page: $page,
            perPage: $perPage,
        );
    }

    /**
     * Поиск назначений по ученику — та же семантика, что у GET /users.
     *
     * @param Builder<AssignmentModel> $query
     */
    private function applySearch(Builder $query, ?string $search, bool $searchById): void
    {
        if ($search === null) {
            return;
        }

        if ($searchById) {
            $query->where('student_id', (int) $search);

            return;
        }

        $email = mb_strtolower($search);
        $like = self::escapeLike($email);

        $query->whereIn('student_id', User::query()
            ->select('users.id')
            ->where(function ($q) use ($email, $like): void {
                $q->whereRaw('lower(users.email) = ?', [$email])
                    ->orWhereHas('userData', function ($data) use ($like): void {
                        $data->whereRaw('lower(user_data.first_name) like ?', ["%{$like}%"])
                            ->orWhereRaw('lower(user_data.last_name) like ?', ["%{$like}%"])
                            ->orWhereRaw('lower(user_data.middle_name) like ?', ["%{$like}%"]);
                    });
            }));
    }

    /**
     * Экранирование спецсимволов LIKE (\, %, _), чтобы «%» в поиске
     * не превращался в шаблон «любая подстрока».
     */
    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    public function listByStudent(UserId $studentId): array
    {
        return AssignmentModel::query()
            ->where('student_id', $studentId->value)
            ->get()
            ->map(fn (AssignmentModel $model) => $this->toDomain($model))
            ->all();
    }

    public function exists(CourseId $courseId, UserId $studentId): bool
    {
        return AssignmentModel::query()
            ->where('course_id', $courseId->value)
            ->where('student_id', $studentId->value)
            ->exists();
    }

    private function toDomain(AssignmentModel $model): CourseAssignment
    {
        $createdAt = $model->created_at;

        return CourseAssignment::restore(
            id: new CourseAssignmentId((int) $model->id),
            courseId: new CourseId((int) $model->course_id),
            studentId: new UserId((int) $model->student_id),
            assignedBy: new UserId((int) $model->assigned_by),
            completion: new CourseCompletion((float) $model->completion),
            grade: new CourseGrade((float) $model->grade),
            createdAt: $createdAt === null
                ? new DateTimeImmutable()
                : DateTimeImmutable::createFromInterface($createdAt),
        );
    }
}
