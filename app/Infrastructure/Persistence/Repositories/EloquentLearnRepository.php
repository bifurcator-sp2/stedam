<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Repositories;

use App\Application\Learn\DTOs\LearnListFilter;
use App\Application\Learn\Ports\LearnRepositoryInterface;
use App\Application\Shared\Pagination\PaginatedResult;
use App\Enums\LearnGradeStatus;
use App\Domain\Learn\Entities\Learn as LearnEntity;
use App\Domain\Learn\Enums\LearnStatus;
use App\Domain\Learn\Exceptions\LearnNotFound;
use App\Domain\Learn\ValueObjects\Grade;
use App\Domain\Learn\ValueObjects\LearnAnswers;
use App\Domain\Learn\ValueObjects\LearnGradeId;
use App\Domain\Learn\ValueObjects\LearnId;
use App\Domain\Learn\ValueObjects\LearnQuestions;
use App\Domain\Learn\ValueObjects\LessonId;
use App\Domain\Learn\ValueObjects\ScheduleDate;
use App\Domain\Learn\ValueObjects\SnapshotHash;
use App\Domain\Learn\ValueObjects\UserId;
use App\Models\Learn as LearnModel;
use App\Models\LearnGrade as LearnGradeModel;
use App\Models\User;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;

/**
 * Eloquent-реализация репозитория Прохождений.
 *
 * Единственное место, где доменная сущность ↔ строки БД.
 * Домен не знает о Eloquent; Application — о маппинге колонок.
 */
final class EloquentLearnRepository implements LearnRepositoryInterface
{
    /** Последняя оценка прохождения (learn_grades) — источник grade/pre_grade. */
    private const GRADE_RELATION = 'latestGrade';

    private DateTimeZone $tz;

    public function __construct()
    {
        $this->tz = new DateTimeZone('UTC');
    }

    public function save(LearnEntity $learn): LearnEntity
    {
        return $this->persist($learn, allowInsert: false);
    }

    public function insert(LearnEntity $learn): LearnEntity
    {
        return $this->persist($learn, allowInsert: true);
    }

    /**
     * @param bool $allowInsert true — разрешить INSERT с предвыделенным id
     *                          (reserveId() + withId()); false — только UPDATE.
     */
    private function persist(LearnEntity $learn, bool $allowInsert): LearnEntity
    {
        $model = null;

        if ($learn->id() !== null) {
            $model = LearnModel::query()->find($learn->id()->value);
        }

        if ($model === null) {
            if (!$allowInsert) {
                // Между загрузкой и сохранением модель могли удалить — это
                // доменная ошибка, а не ModelNotFoundException.
                $id = $learn->id()?->value ?? '(new)';
                throw new LearnNotFound("Learn {$id} not found for update");
            }

            $model = new LearnModel();

            // id присваиваем напрямую: его нет в $fillable (mass-assignment
            // не должен позволять менять первичный ключ), но при
            // предвыделенном id (reserveId) он уже «занят» через sequence.
            if ($learn->id() !== null) {
                $model->id = $learn->id()->value;
                $model->exists = false;
            }
        }

        $model->user_id         = $learn->userId()->value;
        $model->lesson_id       = $learn->lessonId()->value;
        $model->learn_domain_id = $learn->learnDomainId();
        $model->plane_schedule_id = $learn->planeScheduleId();
        $model->lesson_snapshot = $learn->snapshot()?->value;
        $model->status          = $learn->status();
        $model->status_date     = $learn->statusDate();
        $model->schedule_date   = $learn->scheduleDate()?->value;
        $model->started_at      = $learn->startedAt();
        $model->graded_by       = $learn->gradedBy()?->value;
        $model->answers         = $this->answersToPersist($learn);
        $model->questions       = $learn->questions()->toArray();
        $model->complete_date   = $learn->completedAt();
        $model->archived_at     = $learn->archivedAt();

        $model->save();

        return $learn->id() === null
            ? $learn->withId(new LearnId($model->id))
            : $learn;
    }

    public function getById(LearnId $id): LearnEntity
    {
        $model = LearnModel::query()->with(self::GRADE_RELATION)->find($id->value);

        if ($model === null) {
            throw new LearnNotFound("Learn {$id->value} not found");
        }

        return $this->toEntity($model);
    }

    public function findByIdWithinScope(LearnId $id, array $visibleUserIds): ?LearnEntity
    {
        if ($visibleUserIds === []) {
            return null;
        }

        $model = LearnModel::query()
            ->with(self::GRADE_RELATION)
            ->where('id', $id->value)
            ->whereIn('user_id', $visibleUserIds)
            ->first();

        return $model === null ? null : $this->toEntity($model);
    }

    public function listWithinScope(array $visibleUserIds, LearnListFilter $filter): PaginatedResult
    {
        $query = LearnModel::query()
            ->whereIn('user_id', $visibleUserIds)
            ->orderByDesc('id');

        if (!$filter->includeArchived) {
            $query->whereNull('archived_at');
        }

        if ($filter->statuses !== []) {
            $query->whereIn(
                'status',
                array_map(static fn (LearnStatus $s): string => $s->value, $filter->statuses),
            );
        }

        if ($filter->lessonId !== null) {
            $query->where('lesson_id', $filter->lessonId->value);
        }

        if ($filter->dateFrom !== null) {
            $query->where('created_at', '>=', $filter->dateFrom);
        }

        if ($filter->dateTo !== null) {
            $query->where('created_at', '<=', $filter->dateTo);
        }

        $this->applySearch($query, $filter->search);

        $perPage = max(1, min($filter->perPage, 100));
        $page = max(1, $filter->page);

        $total = (clone $query)->count();
        $models = $query->with(['user.userData', 'lesson.taxonomies:id', self::GRADE_RELATION])->forPage($page, $perPage)->get();

        return new PaginatedResult(
            items: $models->all(),
            total: $total,
            page: $page,
            perPage: $perPage,
        );
    }

    /**
     * Приоритетный поиск по learns (внутри уже заданного scope):
     *
     *   1. search — целое число и есть совпадения по id learns / lessons /
     *      learns.user_id → расширенный числовой фильтр;
     *   2. иначе — по ФИО владельца (подстрока) или его email (полное
     *      совпадение): user_data + users.name + users.email;
     *   3. иначе — по title/description урока (по словам, все слова обязательны).
     *
     * Пустой результат на шаге 1 не оставляет список пустым: переходим
     * к следующей интерпретации.
     *
     * @param Builder<LearnModel> $query
     */
    private function applySearch(Builder $query, ?string $search): void
    {
        $term = $search === null ? '' : trim($search);
        if ($term === '') {
            return;
        }

        if (preg_match('/^\d{1,18}$/', $term) === 1) {
            $id = (int) $term;

            $matched = (clone $query)
                ->where(fn (Builder $q) => $q
                    ->where('id', $id)
                    ->orWhere('lesson_id', $id)
                    ->orWhere('user_id', $id))
                ->exists();

            if ($matched) {
                $query->where(fn (Builder $q) => $q
                    ->where('id', $id)
                    ->orWhere('lesson_id', $id)
                    ->orWhere('user_id', $id));

                return;
            }
        }

        $userIds = $this->userIdsMatchingTerm($term);
        if ($userIds !== []) {
            $query->whereIn('user_id', $userIds);

            return;
        }

        $this->applyLessonTitleSearch($query, $term);
    }

    /**
     * Id пользователей, у которых имя/фамилия/отчество/name содержат
     * поисковый термин, либо email совпадает с термином ПОЛНОСТЬЮ
     * (без учёта регистра).
     *
     * @return list<int>
     */
    private function userIdsMatchingTerm(string $term): array
    {
        $like = '%'.$term.'%';
        $email = mb_strtolower($term);

        return User::query()
            ->where(fn (Builder $q) => $q
                ->where('name', 'ILIKE', $like)
                ->orWhereRaw('lower(users.email) = ?', [$email])
                ->orWhereHas('userData', fn (Builder $d) => $d
                    ->where('first_name', 'ILIKE', $like)
                    ->orWhere('last_name', 'ILIKE', $like)
                    ->orWhere('middle_name', 'ILIKE', $like)))
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Поиск по title/description урока. Каждое слово ищется как подстрока
     * хотя бы в одном из полей (AND между словами, OR между полями).
     *
     * @param Builder<LearnModel> $query
     */
    private function applyLessonTitleSearch(Builder $query, string $term): void
    {
        $words = array_values(array_filter(
            preg_split('/\s+/u', $term) ?: [],
            static fn (string $w): bool => $w !== '',
        ));

        if ($words === []) {
            return;
        }

        $query->whereHas('lesson', function (Builder $lesson) use ($words): void {
            foreach ($words as $word) {
                $like = '%'.$word.'%';
                $lesson->where(fn (Builder $l) => $l
                    ->where('title', 'ILIKE', $like)
                    ->orWhere('description', 'ILIKE', $like));
            }
        });
    }

    public function findActiveByUserAndLesson(UserId $userId, LessonId $lessonId): ?LearnEntity
    {
        $model = LearnModel::query()
            ->where('user_id', $userId->value)
            ->where('lesson_id', $lessonId->value)
            // §14.8: архивация ортогональна статусу — архивное created/scheduled
            // не должно попадать в «активное» для идемпотентности старта (§10.1).
            ->whereNull('archived_at')
            ->whereNotIn('status', [LearnStatus::Graded->value])
            ->orderByDesc('id')
            ->with(self::GRADE_RELATION)
            ->first();

        return $model === null ? null : $this->toEntity($model);
    }

    public function listScheduledUnstartedByPlan(int $planeScheduleId): array
    {
        return LearnModel::query()
            ->where('plane_schedule_id', $planeScheduleId)
            ->where('status', LearnStatus::Scheduled->value)
            ->whereNull('started_at')
            ->whereNull('archived_at')
            ->orderBy('schedule_date')
            ->orderBy('id')
            ->with(self::GRADE_RELATION)
            ->get()
            ->map(fn (LearnModel $model): LearnEntity => $this->toEntity($model))
            ->all();
    }

    public function hasStartedLearnForPlan(int $planeScheduleId): bool
    {
        return LearnModel::query()
            ->where('plane_schedule_id', $planeScheduleId)
            ->whereIn('status', [
                LearnStatus::InProgress->value,
                LearnStatus::Done->value,
                LearnStatus::Graded->value,
            ])
            ->exists();
    }

    public function findActiveForPlan(
        UserId $userId,
        LessonId $lessonId,
        ?int $planeScheduleId,
        ?int $learnDomainId,
    ): ?LearnEntity {
        $query = LearnModel::query()
            ->where('user_id', $userId->value)
            ->where('lesson_id', $lessonId->value)
            ->whereNull('archived_at')
            ->whereNotIn('status', [LearnStatus::Graded->value]);

        if ($planeScheduleId !== null) {
            $query->where('plane_schedule_id', $planeScheduleId);
        } else {
            $query->whereNull('plane_schedule_id');
        }

        if ($learnDomainId !== null) {
            $query->where('learn_domain_id', $learnDomainId);
        }

        $model = $query
            ->orderByDesc('id')
            ->with(self::GRADE_RELATION)
            ->first();

        return $model === null ? null : $this->toEntity($model);
    }

    public function listByPlanAndUser(int $planeScheduleId, int $userId): array
    {
        return LearnModel::query()
            ->where('plane_schedule_id', $planeScheduleId)
            ->where('user_id', $userId)
            ->with(self::GRADE_RELATION)
            ->orderBy('id')
            ->get()
            ->map(fn (LearnModel $model): LearnEntity => $this->toEntity($model))
            ->all();
    }

    public function hasLearnForUsers(array $userIds, int $lessonId): bool
    {
        if ($userIds === []) {
            return false;
        }

        return LearnModel::query()
            ->whereIn('user_id', $userIds)
            ->where('lesson_id', $lessonId)
            ->whereNull('archived_at')
            ->exists();
    }

    public function lessonIdsWithLearnsForUsers(array $userIds, array $lessonIds): array
    {
        if ($userIds === [] || $lessonIds === []) {
            return [];
        }

        return LearnModel::query()
            ->whereIn('user_id', $userIds)
            ->whereIn('lesson_id', $lessonIds)
            ->whereNull('archived_at')
            ->distinct()
            ->pluck('lesson_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    public function findIdOfUnfinishedLearn(UserId $userId, LessonId $lessonId): ?LearnId
    {
        $learnId = LearnModel::query()
            ->where('user_id', $userId->value)
            ->where('lesson_id', $lessonId->value)
            ->where('status', LearnStatus::Done->value)
            ->whereDoesntHave(
                self::GRADE_RELATION,
                static fn (Builder $grade) => $grade->where('status', LearnGradeStatus::Graded->value),
            )
            ->orderByDesc('id')
            ->value('id');

        return $learnId === null ? null : new LearnId((int) $learnId);
    }

    public function findGradeIdByLearnId(LearnId $learnId): ?LearnGradeId
    {
        $gradeId = LearnGradeModel::query()
            ->where('learn_id', $learnId->value)
            ->orderByDesc('id')
            ->value('id');

        return $gradeId === null ? null : new LearnGradeId((int) $gradeId);
    }

    public function ensureGradeRow(LearnId $learnId): LearnGradeId
    {
        $grade = LearnGradeModel::query()->firstOrCreate(['learn_id' => $learnId->value]);

        return new LearnGradeId((int) $grade->id);
    }

    /**
     * Удаление ТОЛЬКО неначатого прохождения (§17.2).
     *
     * Одним DELETE без предварительного SELECT: между чтением и удалением
     * ученик мог нажать «Пройти», и мы бы стёрли начатую работу вместе
     * с ответами. started_at IS NULL — главная защита.
     */
    public function deleteUnstartedByPlan(int $planeScheduleId): int
    {
        return LearnModel::query()
            ->where('plane_schedule_id', $planeScheduleId)
            ->whereIn('status', [LearnStatus::Created->value, LearnStatus::Scheduled->value])
            ->whereNull('started_at')
            ->whereNull('archived_at')
            ->delete();
    }

    public function deleteUnstarted(UserId $userId, LessonId $lessonId): bool
    {
        $deleted = LearnModel::query()
            ->where('user_id', $userId->value)
            ->where('lesson_id', $lessonId->value)
            ->whereIn('status', [LearnStatus::Created->value, LearnStatus::Scheduled->value])
            ->whereNull('started_at')
            ->whereNull('archived_at')
            ->delete();

        return $deleted > 0;
    }

    public function pluckArchivableIds(
        LearnStatus $status,
        \DateTimeImmutable $cutoff,
        int $limit,
    ): array {
        $query = LearnModel::query()
            ->where('status', $status->value)
            ->whereNull('archived_at')
            ->orderBy('id')
            ->limit(max(1, $limit));

        // Опорная дата зависит от статуса — фильтруем по «правильной» колонке.
        if ($status === LearnStatus::Graded) {
            // graded: complete_date, а если пусто — status_date.
            $query->where(function ($q) use ($cutoff) {
                $q->where('complete_date', '<', $cutoff)
                    ->orWhere(function ($q2) use ($cutoff) {
                        $q2->whereNull('complete_date')
                            ->where('status_date', '<', $cutoff);
                    });
            });
        } else {
            // created / scheduled: created_at.
            $query->where('created_at', '<', $cutoff);
        }

        return $query->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    }

    public function reserveId(): LearnId
    {
        // SELECT nextval('learns_id_seq') — предвыделение id без INSERT.
        // Нужно, чтобы сгенерировать questions с сидом по learnId до
        // сохранения агрегата (см. StartLearnAction, спеку §8.2).
        // Пропуски в последовательности безопасны.
        $row = LearnModel::query()->getConnection()->selectOne(
            "SELECT nextval(pg_get_serial_sequence('learns', 'id')) AS id"
        );

        return new LearnId((int) $row->id);
    }

    // ==================== Маппинг ====================

    /**
     * learns.answers к записи.
     *
     * LearnAnswers хранит сырые блоки-штрихи в исходном виде, поэтому
     * маппинг — это просто toArray() без пересборки структуры.
     *
     * @return array<mixed>
     */
    private function answersToPersist(LearnEntity $learn): array
    {
        return $learn->answers()->toArray();
    }

    private function toEntity(LearnModel $model): LearnEntity
    {
        return LearnEntity::reconstitute(
            id: new LearnId($model->id),
            userId: new UserId($model->user_id),
            lessonId: new LessonId($model->lesson_id),
            status: $model->status,
            snapshot: $model->lesson_snapshot !== null
                ? new SnapshotHash($model->lesson_snapshot)
                : null,
            grade: $model->latestGrade?->grade !== null
                ? new Grade((float) $model->latestGrade->grade)
                : null,
            gradedBy: $model->graded_by !== null
                ? new UserId($model->graded_by)
                : null,
            scheduleDate: $model->schedule_date !== null
                ? new ScheduleDate($this->toImmutable($model->schedule_date))
                : null,
            answers: LearnAnswers::fromArray($model->answers ?? []),
            createdAt: $this->toImmutable($model->created_at),
            archivedAt: $model->archived_at !== null
                ? $this->toImmutable($model->archived_at)
                : null,
            statusDate: $this->toImmutable($model->status_date ?? $model->created_at),
            completedAt: $model->complete_date !== null
                ? $this->toImmutable($model->complete_date)
                : null,
            startedAt: $model->started_at !== null
                ? $this->toImmutable($model->started_at)
                : null,
            questions: LearnQuestions::fromArray($model->questions ?? []),
            learnDomainId: $model->learn_domain_id !== null
                ? (int) $model->learn_domain_id
                : null,
            planeScheduleId: $model->plane_schedule_id !== null
                ? (int) $model->plane_schedule_id
                : null,
        );
    }

    private function toImmutable(\DateTimeInterface $date): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($date)->setTimezone($this->tz);
    }
}
