<?php

declare(strict_types=1);

namespace App\Application\Learn\Ports;

use App\Application\Learn\DTOs\LearnListFilter;
use App\Application\Shared\Pagination\PaginatedResult;
use App\Domain\Learn\Entities\Learn;
use App\Domain\Learn\Enums\LearnStatus;
use App\Domain\Learn\ValueObjects\LearnGradeId;
use App\Domain\Learn\ValueObjects\LearnId;
use App\Domain\Learn\ValueObjects\LessonId;
use App\Domain\Learn\ValueObjects\UserId;
use DateTimeImmutable;

interface LearnRepositoryInterface
{
    /**
     * Сохраняет Learn. Если id === null — INSERT, возвращает копию с присвоенным id.
     * Если id задан — UPDATE; отсутствие строки — доменная ошибка LearnNotFound.
     */
    public function save(Learn $learn): Learn;

    /**
     * INSERT прохождения с id, предвыделенным reserveId().
     *
     * Отдельный метод (а не «save угадает»), потому что «строка есть / строки
     * нет» здесь определяет вызывающий код: сценарий старта знает, что
     * прохождение новое, и что id взяли из последовательности заранее.
     *
     * @throws \LogicException если id у агрегата не задан
     */
    public function insert(Learn $learn): Learn;

    /**
     * @throws \App\Domain\Learn\Exceptions\LearnNotFound
     */
    public function getById(LearnId $id): Learn;

    /**
     * Прохождение по id, но только если его владелец входит в заданный scope.
     * Нужно для чтения/записи с учётом контекста. null — нет такого ИЛИ вне scope.
     *
     * @param list<int> $visibleUserIds
     */
    public function findByIdWithinScope(LearnId $id, array $visibleUserIds): ?Learn;

    /**
     * Постраничный список прохождений владельцев из scope.
     *
     * Элементы — Eloquent-модели App\Models\Learn с загруженным `user`:
     * список отдаётся «тонкой» проекцией, где нужен владелец прохождения.
     *
     * @param list<int> $visibleUserIds
     * @return PaginatedResult<\App\Models\Learn>
     */
    public function listWithinScope(array $visibleUserIds, LearnListFilter $filter): PaginatedResult;

    /**
     * Активное прохождение (не терминальное) по паре user+lesson.
     * Нужно для идемпотентности StartLearnAction.
     */
    public function findActiveByUserAndLesson(UserId $userId, LessonId $lessonId): ?Learn;

    /**
     * Активное прохождение в точном контексте плана/домена
     * (docs/scheduler.md §2.3.5): пара «ученик–урок» разделяется по
     * (plane_schedule_id, learn_domain_id).
     *
     * Для learns из плана передаётся planId; для standalone — planId = null
     * и домен personal.
     */
    /**
     * Запланированные, но ещё не начатые прохождения конкретного плана
     * (status = scheduled, started_at IS NULL, не архивные).
     * Нужны перепланированию (docs/scheduler.md §2.5.5).
     *
     * @return list<Learn>
     */
    public function listScheduledUnstartedByPlan(int $planeScheduleId): array;

    /**
     * Есть ли по плану хоть одно начатое прохождение
     * (in_progress/done/graded). Пока false — план можно сдвигать
     * (docs/scheduler.md §2.3.2, §2.5.5).
     */
    public function hasStartedLearnForPlan(int $planeScheduleId): bool;

    public function findActiveForPlan(
        UserId $userId,
        LessonId $lessonId,
        ?int $planeScheduleId,
        ?int $learnDomainId,
    ): ?Learn;

    /**
     * Все прохождения ученика по конкретному плану (включая завершённые).
     * Нужны последовательной выдаче learns и проверке порядка уроков.
     *
     * @return list<Learn>
     */
    public function listByPlanAndUser(int $planeScheduleId, int $userId): array;

    /**
     * Есть ли у кого-либо из пользователей неархивный learn этого урока.
     *
     * Метод используется для проверки доступа к содержимому урока: у
     * ученика (или у наблюдаемого ребёнка) должен быть learn, прежде чем
     * открывать урок даже на просмотр.
     *
     * @param list<int> $userIds
     */
    public function hasLearnForUsers(array $userIds, int $lessonId): bool;

    /**
     * Какие из уроков имеют хотя бы один неархивный learn у указанных
     * пользователей. Для фильтрации списков и состава курса без N+1.
     *
     * @param list<int> $userIds
     * @param list<int> $lessonIds
     * @return list<int>
     */
    public function lessonIdsWithLearnsForUsers(array $userIds, array $lessonIds): array;

    /**
     * Id прохождения (status = done) по паре user+lesson, которое ещё не
     * оценено: строки learn_grades нет либо её status ≠ graded.
     * null — такого прохождения нет.
     *
     * Нужно для старта: повторный «Начать» по отправленному на проверку
     * уроку уводит клиента к результату (/grade/{learnId}), а не создаёт
     * новое прохождение.
     */
    public function findIdOfUnfinishedLearn(UserId $userId, LessonId $lessonId): ?LearnId;

    /**
     * Id последней оценки (learn_grades) конкретного прохождения. null — строки нет.
     *
     * Нужно после отправки на проверку: клиент уходит на /grade/{id}
     * (LearnController::markDone → RedirectConflict).
     */
    public function findGradeIdByLearnId(LearnId $learnId): ?LearnGradeId;

    /**
     * Заводит строку оценки (learn_grades) для прохождения, если её ещё нет,
     * и возвращает её id. Нужно при переходе в done: клиент уходит на
     * /grade/{id} сразу, а оценщик пишет в ту же строку (updateOrCreate).
     */
    public function ensureGradeRow(LearnId $learnId): LearnGradeId;

    /**
     * Резервирует id из последовательности learns (SELECT nextval) БЕЗ INSERT.
     *
     * Нужен для генерации questions с сидом по learnId ДО сохранения:
     * сид = f(userId, learnId, blockIndex), значит learnId должен быть
     * известен до того, как агрегат получает строку в БД.
     * На этом id либо затем делается INSERT с withId(), либо он теряется
     * (пропуски в последовательности безопасны).
     */
    public function reserveId(): LearnId;

    /**
     * Удаляет активное прохождение, если оно ЕЩЁ НЕ НАЧАТО (§17.2).
     *
     * Критерий: status ∈ {created, scheduled} И started_at IS NULL.
     * Один DELETE без предварительного чтения агрегата — иначе между
     * SELECT и DELETE ученик успеет нажать «Пройти», и мы сотрём начатое
     * прохождение вместе с ответами.
     *
     * @return bool true, если строка была удалена
     */
    public function deleteUnstarted(UserId $userId, LessonId $lessonId): bool;

    /**
     * Физически удалить НЕ начатые прохождения, созданные планом
     * (docs/scheduler.md §2.3.2: удаление плана).
     *
     * Критерий тот же, что у deleteUnstarted: status ∈ {created, scheduled}
     * и started_at IS NULL. Начатые/завершённые не трогаются.
     *
     * @return int число удалённых строк
     */
    public function deleteUnstartedByPlan(int $planeScheduleId): int;

    /**
     * Ids прохождений в заданном статусе, не архивированных, чья «опорная»
     * дата для этого статуса строго раньше $cutoff.
     *
     * Опорная дата:
     *   graded    → complete_date (fallback status_date)
     *   created   → created_at
     *   scheduled → created_at
     *
     * Нужно для системной архивации (крон).
     *
     * @return list<int>
     */
    public function pluckArchivableIds(
        LearnStatus $status,
        DateTimeImmutable $cutoff,
        int $limit,
    ): array;
}
