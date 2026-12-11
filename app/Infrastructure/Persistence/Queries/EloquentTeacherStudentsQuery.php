<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Queries;

use App\Application\Learn\DTOs\StudentSummary;
use App\Application\Learn\Ports\TeacherStudentsQueryInterface;
use App\Application\Shared\Pagination\PaginatedResult;
use App\Domain\Learn\Enums\LearnStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Список учеников + агрегаты по learns (count/status/avg score).
 *
 * Агрегаты считаются подзапросами-подсчётами через withCount по связи learns,
 * чтобы не тянуть дубликаты join'ом. Средняя оценка — подзапрос по
 * learn_grades (последняя строка оценки каждого прохождения).
 */
final class EloquentTeacherStudentsQuery implements TeacherStudentsQueryInterface
{
    public function paginate(
        array $studentIds,
        ?string $search,
        int $page,
        int $perPage,
    ): PaginatedResult {
        // Оценка живёт в learn_grades (доля 0..1): среднее берём отдельным
        // подзапросом по последней строке оценки каждого оценённого прохождения.
        $avgGrade = DB::table('learn_grades')
            ->selectRaw('avg(grade)')
            ->join('learns', 'learns.id', '=', 'learn_grades.learn_id')
            ->whereColumn('learns.user_id', 'users.id')
            ->where('learns.status', LearnStatus::Graded->value)
            ->whereRaw('learn_grades.id = ('
                .'select lg.id from learn_grades lg'
                .' where lg.learn_id = learns.id'
                .' order by lg.id desc limit 1)');

        $query = User::query()
            ->whereIn('id', $studentIds)
            ->withCount([
                'learns as learns_count',
                'learns as in_progress_count' => fn (Builder $q) => $q->where('status', LearnStatus::InProgress->value),
                'learns as awaiting_grade_count' => fn (Builder $q) => $q->where('status', LearnStatus::Done->value),
                'learns as graded_count' => fn (Builder $q) => $q->where('status', LearnStatus::Graded->value),
            ])
            ->selectSub($avgGrade, 'avg_grade')
            ->orderBy('name')
            ->orderBy('id');

        if ($search !== null && trim($search) !== '') {
            $term = trim($search);
            $like = '%'.$term.'%';

            // Имя — подстрока; email — только полное совпадение (без учёта
            // регистра), иначе поиск находил бы похожие адреса.
            $query->where(function (Builder $q) use ($term, $like) {
                $q->where('name', 'ILIKE', $like)
                    ->orWhereRaw('lower(users.email) = ?', [mb_strtolower($term)]);
            });
        }

        /** @var \Illuminate\Pagination\LengthAwarePaginator $paginator */
        $paginator = $query->paginate(perPage: $perPage, page: $page);

        $items = array_map(
            static fn (User $u): StudentSummary => new StudentSummary(
                id: (int) $u->id,
                name: (string) $u->name,
                email: (string) $u->email,
                learnsCount: (int) ($u->learns_count ?? 0),
                inProgress: (int) ($u->in_progress_count ?? 0),
                awaitingGrade: (int) ($u->awaiting_grade_count ?? 0),
                graded: (int) ($u->graded_count ?? 0),
                avgScore: $u->avg_grade !== null ? round((float) $u->avg_grade, 2) : null,
            ),
            $paginator->items(),
        );

        return new PaginatedResult(
            items: $items,
            total: $paginator->total(),
            page: $paginator->currentPage(),
            perPage: $paginator->perPage(),
        );
    }
}
