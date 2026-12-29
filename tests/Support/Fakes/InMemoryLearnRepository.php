<?php

declare(strict_types=1);

namespace Tests\Support\Fakes;

use App\Application\Learn\DTOs\LearnListFilter;
use App\Application\Learn\Ports\LearnRepositoryInterface;
use App\Application\Shared\Pagination\PaginatedResult;
use App\Domain\Learn\Entities\Learn;
use App\Domain\Learn\Exceptions\LearnNotFound;
use App\Domain\Learn\ValueObjects\LearnGradeId;
use App\Domain\Learn\ValueObjects\LearnId;
use App\Domain\Learn\ValueObjects\LessonId;
use App\Domain\Learn\ValueObjects\UserId;
use App\Models\Learn as LearnModel;

final class InMemoryLearnRepository implements LearnRepositoryInterface
{
    /** @var array<int, Learn> */
    private array $items = [];
    private int $nextId = 1;

    /**
     * @return list<Learn>
     */
    public function all(): array
    {
        return array_values($this->items);
    }

    public function hasLearnForUsers(array $userIds, int $lessonId): bool
    {
        foreach ($this->items as $learn) {
            if (in_array($learn->userId()->value, $userIds, true)
                && $learn->lessonId()->value === $lessonId
                && !$learn->isArchived()
            ) {
                return true;
            }
        }

        return false;
    }

    public function lessonIdsWithLearnsForUsers(array $userIds, array $lessonIds): array
    {
        $allowed = array_flip($lessonIds);
        $result = [];

        foreach ($this->items as $learn) {
            if (in_array($learn->userId()->value, $userIds, true)
                && isset($allowed[$learn->lessonId()->value])
                && !$learn->isArchived()
            ) {
                $result[$learn->lessonId()->value] = true;
            }
        }

        return array_map('intval', array_keys($result));
    }

    public function listByPlanAndUser(int $planeScheduleId, int $userId): array
    {
        $learns = array_values(array_filter(
            $this->items,
            static fn (Learn $learn): bool => $learn->planeScheduleId() === $planeScheduleId
                && $learn->userId()->value === $userId,
        ));

        usort($learns, static fn (Learn $a, Learn $b): int =>
            $a->id()?->value <=> $b->id()?->value
        );

        return $learns;
    }

    /** @var array<int, int> learnId => последний grade id */
    private array $gradeIds = [];
    private int $nextGradeId = 1;

    public function save(Learn $learn): Learn
    {
        if ($learn->id() === null) {
            $learn = $learn->withId(new LearnId($this->nextId++));
        } elseif (!isset($this->items[$learn->id()->value])) {
            // Строгий UPDATE: строки нет — доменная ошибка (как в Eloquent-репо).
            throw new LearnNotFound("Learn {$learn->id()->value} not found for update");
        }

        $this->items[$learn->id()->value] = $learn;

        return $learn;
    }

    public function findGradeIdByLearnId(LearnId $learnId): ?LearnGradeId
    {
        $id = $this->gradeIds[$learnId->value] ?? null;

        return $id === null ? null : new LearnGradeId($id);
    }

    public function ensureGradeRow(LearnId $learnId): LearnGradeId
    {
        if (!isset($this->items[$learnId->value])) {
            throw new LearnNotFound("Learn {$learnId->value} not found");
        }

        $this->gradeIds[$learnId->value] ??= $this->nextGradeId++;

        return new LearnGradeId($this->gradeIds[$learnId->value]);
    }

    public function insert(Learn $learn): Learn
    {
        $id = $learn->id() ?? throw new \LogicException('insert() requires a pre-reserved id');

        $this->items[$id->value] = $learn;
        $this->nextId = max($this->nextId, $id->value + 1);

        return $learn;
    }

    public function getById(LearnId $id): Learn
    {
        return $this->items[$id->value]
            ?? throw new LearnNotFound("Learn {$id->value} not found");
    }

    public function reserveId(): LearnId
    {
        return new LearnId($this->nextId++);
    }

    /**
     * §17.2: удаляет только НЕначатое прохождение.
     * Критерий тот же, что в БД: created/scheduled И started_at IS NULL.
     */
    public function deleteUnstarted(UserId $userId, LessonId $lessonId): bool
    {
        foreach ($this->items as $id => $learn) {
            $isUnstarted = in_array(
                $learn->status(),
                [\App\Domain\Learn\Enums\LearnStatus::Created, \App\Domain\Learn\Enums\LearnStatus::Scheduled],
                true,
            ) && $learn->startedAt() === null && !$learn->isArchived();

            if ($learn->userId()->equals($userId)
                && $learn->lessonId()->value === $lessonId->value
                && $isUnstarted
            ) {
                unset($this->items[$id]);

                return true;
            }
        }

        return false;
    }

    public function deleteUnstartedByPlan(int $planeScheduleId): int
    {
        $deleted = 0;

        foreach ($this->items as $id => $learn) {
            $isUnstarted = in_array(
                $learn->status(),
                [\App\Domain\Learn\Enums\LearnStatus::Created, \App\Domain\Learn\Enums\LearnStatus::Scheduled],
                true,
            ) && $learn->startedAt() === null && !$learn->isArchived();

            if ($learn->planeScheduleId() === $planeScheduleId && $isUnstarted) {
                unset($this->items[$id]);
                $deleted++;
            }
        }

        return $deleted;
    }

    public function findActiveByUserAndLesson(UserId $userId, LessonId $lessonId): ?Learn
    {
        foreach ($this->items as $learn) {
            if ($learn->userId()->equals($userId)
                && $learn->lessonId()->value === $lessonId->value
                && !$learn->status()->isTerminal()
                && !$learn->isArchived() // §14.8: архивное — не «активное»
            ) {
                return $learn;
            }
        }

        return null;
    }

    public function listScheduledUnstartedByPlan(int $planeScheduleId): array
    {
        $learns = array_values(array_filter(
            $this->items,
            static fn (Learn $learn): bool => $learn->planeScheduleId() === $planeScheduleId
                && $learn->status() === \App\Domain\Learn\Enums\LearnStatus::Scheduled
                && $learn->startedAt() === null
                && !$learn->isArchived(),
        ));

        usort($learns, static fn (Learn $a, Learn $b): int =>
            $a->scheduleDate()?->value->getTimestamp() <=> $b->scheduleDate()?->value->getTimestamp()
            ?: $a->id()?->value <=> $b->id()?->value
        );

        return $learns;
    }

    public function hasStartedLearnForPlan(int $planeScheduleId): bool
    {
        foreach ($this->items as $learn) {
            if ($learn->planeScheduleId() !== $planeScheduleId) {
                continue;
            }

            if (in_array($learn->status(), [
                \App\Domain\Learn\Enums\LearnStatus::InProgress,
                \App\Domain\Learn\Enums\LearnStatus::Done,
                \App\Domain\Learn\Enums\LearnStatus::Graded,
            ], true)) {
                return true;
            }
        }

        return false;
    }

    public function findActiveForPlan(
        UserId $userId,
        LessonId $lessonId,
        ?int $planeScheduleId,
        ?int $learnDomainId,
    ): ?Learn {
        foreach ($this->items as $learn) {
            if ($learn->userId()->equals($userId)
                && $learn->lessonId()->value === $lessonId->value
                && $learn->planeScheduleId() === $planeScheduleId
                && ($learnDomainId === null || $learn->learnDomainId() === $learnDomainId)
                && !$learn->status()->isTerminal()
                && !$learn->isArchived()
            ) {
                return $learn;
            }
        }

        return null;
    }

    /**
     * Фейк не хранит статус learn_grades: прохождение в done считается
     * неоценённым, если для него ещё не заведена строка оценки (gradeIds).
     * То есть graded-прохождение без строки learn_grades здесь тоже
     * вернётся как unfinished — этого достаточно тестам старта.
     */
    public function findIdOfUnfinishedLearn(UserId $userId, LessonId $lessonId): ?LearnId
    {
        foreach ($this->items as $learn) {
            if ($learn->userId()->equals($userId)
                && $learn->lessonId()->value === $lessonId->value
                && $learn->status() === \App\Domain\Learn\Enums\LearnStatus::Done
                && !isset($this->gradeIds[$learn->id()->value])
            ) {
                return $learn->id();
            }
        }

        return null;
    }

    public function findByIdWithinScope(LearnId $id, array $visibleUserIds): ?Learn
    {
        $learn = $this->items[$id->value] ?? null;

        if ($learn === null) {
            return null;
        }

        return in_array($learn->userId()->value, $visibleUserIds, true) ? $learn : null;
    }

    public function listWithinScope(array $visibleUserIds, LearnListFilter $filter): PaginatedResult
    {
        $filtered = array_values(array_filter(
            $this->items,
            static function (Learn $learn) use ($visibleUserIds, $filter): bool {
                if (!in_array($learn->userId()->value, $visibleUserIds, true)) {
                    return false;
                }
                if (!$filter->includeArchived && $learn->isArchived()) {
                    return false;
                }
                if ($filter->statuses !== []
                    && !in_array($learn->status(), $filter->statuses, true)
                ) {
                    return false;
                }
                if ($filter->lessonId !== null
                    && $learn->lessonId()->value !== $filter->lessonId->value
                ) {
                    return false;
                }

                // Числовой поиск по id/lesson_id/user_id (без ФИО/названий —
                // фейк не знает о users/lessons).
                $search = $filter->search === null ? '' : trim($filter->search);
                if ($search !== '' && ctype_digit($search)) {
                    $id = (int) $search;
                    if ($learn->id()?->value !== $id
                        && $learn->lessonId()->value !== $id
                        && $learn->userId()->value !== $id
                    ) {
                        return false;
                    }
                }

                return true;
            },
        ));

        // Новые — первыми (по id desc), как в Eloquent-реализации.
        usort($filtered, static fn (Learn $a, Learn $b): int => $b->id()?->value <=> $a->id()?->value);

        $perPage = max(1, min($filter->perPage, 100));
        $page = max(1, $filter->page);
        $total = count($filtered);
        $items = array_slice($filtered, ($page - 1) * $perPage, $perPage);

        return new PaginatedResult(
            items: array_map($this->toModel(...), $items),
            total: $total,
            page: $page,
            perPage: $perPage,
        );
    }

    /**
     * Минимальная проекция доменной сущности в Eloquent-модель (с id), чтобы
     * фейк отдавал те же элементы, что и Eloquent-репозиторий.
     */
    private function toModel(Learn $learn): LearnModel
    {
        $model = new LearnModel();
        $model->forceFill([
            'id'            => $learn->id()?->value,
            'user_id'       => $learn->userId()->value,
            'lesson_id'     => $learn->lessonId()->value,
            'status'        => $learn->status(),
            'status_date'   => $learn->statusDate(),
            'schedule_date' => $learn->scheduleDate()?->value,
            'graded_by'     => $learn->gradedBy()?->value,
            'complete_date' => $learn->completedAt(),
            'archived_at'   => $learn->archivedAt(),
            'created_at'    => $learn->createdAt(),
        ]);

        return $model;
    }

    public function pluckArchivableIds(
        \App\Domain\Learn\Enums\LearnStatus $status,
        \DateTimeImmutable $cutoff,
        int $limit,
    ): array {
        $ids = [];

        foreach ($this->items as $learn) {
            if (count($ids) >= $limit) {
                break;
            }
            if ($learn->status() !== $status || $learn->isArchived()) {
                continue;
            }

            $reference = $status === \App\Domain\Learn\Enums\LearnStatus::Graded
                ? ($learn->completedAt() ?? $learn->statusDate())
                : $learn->createdAt();

            if ($reference < $cutoff) {
                $ids[] = $learn->id()->value;
            }
        }

        return $ids;
    }
}
