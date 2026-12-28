<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Learn\Actions\CancelLearnAction;
use App\Application\Learn\Actions\GetActualLessonsAction;
use App\Application\Learn\Actions\GetLearnSnapshotAction;
use App\Application\Learn\Actions\GetLearnAction;
use App\Application\Learn\Actions\GradeLearnAction;
use App\Application\Learn\Actions\ListLearnsAction;
use App\Application\Learn\Actions\ListParentChildrenAction;
use App\Application\Learn\Actions\ListParentLearnsAction;
use App\Application\Learn\Actions\ListTeacherStudentsAction;
use App\Application\Learn\Actions\LearnSaveAction;
use App\Application\Lessons\Actions\ListLessonsAction;
use App\Application\Learn\Actions\MarkDoneAction;
use App\Application\Learn\Actions\ScheduleLearnAction;
use App\Application\Learn\Actions\SaveLearnCommentsAction;
use App\Application\Learn\Actions\StartLearnAction;
use App\Application\Learn\Context\ContextResolverInterface;
use App\Application\Learn\Context\ViewerRole;
use App\Application\Scheduling\Actions\CreateStandaloneLearnAction;
use App\Application\Learn\Ports\LearnRepositoryInterface;
use App\Application\Learn\Ports\SnapshotReaderInterface;
use App\Application\Lessons\Actions\ListLessonTypesAction;
use App\Application\Lessons\DTOs\LessonTypeOption;
use App\Application\Lessons\Enums\ActualLessonsScope;
use App\Application\Lessons\Ports\LessonRepositoryInterface;
use App\Application\Learn\DTOs\GradeLearnData;
use App\Application\Learn\DTOs\LearnListFilter;
use App\Application\Learn\DTOs\LearnSaveData;
use App\Application\Learn\DTOs\MarkDoneData;
use App\Application\Learn\DTOs\SaveCommentsData;
use App\Application\Learn\DTOs\ScheduleLearnData;
use App\Application\Learn\DTOs\StartLearnData;
use App\Domain\Learn\Entities\Learn as LearnEntity;
use App\Domain\Learn\Enums\LearnStatus;
use App\Domain\Learn\ValueObjects\Grade;
use App\Domain\Learn\ValueObjects\LearnId;
use App\Domain\Learn\ValueObjects\SnapshotHash;
use App\Domain\Learn\ValueObjects\LessonId;
use App\Domain\Lessons\ValueObjects\LessonId as LessonsLessonId;
use App\Domain\Learn\ValueObjects\ScheduleDate;
use App\Domain\Learn\ValueObjects\UserId;
use App\Domain\LearningDomains\ValueObjects\UserId as DomainUserId;
use App\Domain\Shared\Exceptions\RedirectConflict;
use App\Http\Resources\LearnListResource;
use App\Http\Resources\LearnResource;
use App\Http\Resources\LessonListResource;
use App\Http\Resources\LessonTypeResource;
use App\Infrastructure\Blocks\TestsResolver;
use App\Models\Learn as LearnModel;
use App\Models\Lesson;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class LearnController
{
    /**
     * Каталог опубликованных уроков (для всех ролей): таксономия + поиск.
     *
     * GET /lessons/learn?tax=<id>&search=<...>&page=1&per_page=20
     */
    public function list_learn(Request $request, ListLessonsAction $listLessons): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $page = max(1, (int) $request->integer('page', 1));
        $perPage = max(1, min((int) $request->integer('per_page', 20), 100));

        $result = $listLessons->paginate(
            $request->query() + ['only_published' => true],
            $page,
            $perPage,
        );

        return response()->json([
            'data' => LessonListResource::collection($result->items)->resolve($request),
            'meta' => [
                'current_page' => $result->page,
                'per_page' => $result->perPage,
                'has_more_pages' => $result->hasMorePages(),
                'from' => $result->items === [] ? null : ($result->page - 1) * $result->perPage + 1,
                'to' => $result->items === [] ? null : ($result->page - 1) * $result->perPage + count($result->items),
            ],
        ]);
    }

    /**
     * Актуальные уроки: опубликованные, без учёта автора и таксономии.
     * Только уроки, для которых у текущего ученика есть learn с schedule_date.
     *
     * GET /lessons/actual?search=<...>&filter=<unassigned|assigned|continue|grades>&page=1&per_page=20
     *
     * Без filter — сортировка по updated_at (недавно обновлённые — вверху).
     * С filter — срез по learns текущего пользователя (см. ActualLessonsScope).
     */
    public function getActualLessons(Request $request, GetActualLessonsAction $getActualLessons): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $request->validate([
            'filter' => ['nullable', 'string', Rule::enum(ActualLessonsScope::class)],
        ]);

        $page = max(1, (int) $request->integer('page', 1));
        $perPage = max(1, min((int) $request->integer('per_page', 20), 100));

        $result = $getActualLessons->paginate(
            $request->query(),
            $page,
            $perPage,
            (int) $user->id,
        );

        return response()->json([
            'data' => LessonListResource::collection($result->items)->resolve($request),
            'meta' => [
                'current_page' => $result->page,
                'per_page' => $result->perPage,
                'has_more_pages' => $result->hasMorePages(),
                'from' => $result->items === [] ? null : ($result->page - 1) * $result->perPage + 1,
                'to' => $result->items === [] ? null : ($result->page - 1) * $result->perPage + count($result->items),
            ],
        ]);
    }

    /**
     * Снапшот прохождения: зафиксированная версия урока + её JSON.
     *
     * GET /learn/{learn}/snapshot
     */
    public function snapshot(
        Request $request,
        int $learn,
        GetLearnSnapshotAction $action,
        LearnRepositoryInterface $learns,
        LessonRepositoryInterface $lessons,
        ListLessonTypesAction $listLessonTypes,
    ): JsonResponse {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $learnId = new LearnId($learn);
        $viewerId = new UserId((int) $user->id);

        $data = $action($learnId, $viewerId);

        $data = $data->withLessonTypes(array_map(
            fn (LessonTypeOption $option): array => (new LessonTypeResource($option))->resolve($request),
            $listLessonTypes(),
        ));

        // Метаданные урока обычно уже лежат в снапшоте (отдаём как есть).
        // Fallback — только для старых снапшотов без этих ключей.
        $needsFallback = !$data->hasSnapshotKey('description')
            || !$data->hasSnapshotKey('type')
            || !$data->hasSnapshotKey('complexity')
            || !$data->hasSnapshotKey('taxonomy_ids');

        if ($needsFallback) {
            $lesson = $learns->getById($learnId)->lessonId();
            $lessonModel = Lesson::query()->findOrFail($lesson->value);

            $data = $data->withMetadataFallback(
                description: $lessonModel->description,
                type: $lessonModel->type,
                complexity: $lessonModel->complexity === null ? null : (float) $lessonModel->complexity,
                taxonomyIds: $lessons->taxonomyIdsOf(new LessonsLessonId($lesson->value)),
            );
        }

        return response()->json([
            'learn_id'        => $data->learnId,
            'lesson_snapshot' => $data->hash->value,
            'snapshot_data'   => $data->snapshotDataArray(),
        ]);
    }

    /**
     * Начать прохождение урока (только student).
     *
     * POST /learn/begin
     *
     * Ответ (201) — LearnResource + ключи верхнего уровня:
     *   - answers        — ответы ученика (learns.answers);
     *   - grader_comment — штрихи-комментарии преподавателя
     *                      (learns.grader_comment, [] если пусто).
     */
    public function beginLearnLesson(
        Request $request,
        StartLearnAction $start,
    ): JsonResponse {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        // Право canStart проверяет StartLearnAction по ViewerContext.

        $validated = $request->validate([
            'lesson_id' => ['required', 'integer', 'exists:lessons,id'],
            // Опциональный контекст плана/домена (docs/scheduler.md §2.3.5):
            // позволяет стартовать конкретное запланированное прохождение.
            'plane_schedule_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'learn_domain_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        $learn = $start(new StartLearnData(
            userId: new UserId((int) $user->id),
            lessonId: new LessonId((int) $validated['lesson_id']),
            planeScheduleId: isset($validated['plane_schedule_id'])
                ? (int) $validated['plane_schedule_id']
                : null,
            learnDomainId: isset($validated['learn_domain_id'])
                ? (int) $validated['learn_domain_id']
                : null,
        ));

        $learnModel = LearnModel::query()->findOrFail($learn->id()->value);

        return response()->json(
            array_merge(
                (new LearnResource($learn))->resolve($request),
                [
                    'answers'        => $learnModel->answers ?? [],
                    'grader_comment' => $learnModel->grader_comment ?? [],
                ],
            ),
            201,
        );
    }

    /**
     * Сохранение learn (только владелец — своё прохождение).
     *
     * body: { learn_id: int, answers: [ { version: int, strokes: [...] }, ... ] }
     *
     * Ответ: { learn_id, answers, grader_comment } — grader_comment
     * берётся из learns.grader_comment ([] если пусто).
     */
    public function saveLearn(Request $request, LearnSaveAction $action): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $validated = $request->validate([
            'learn_id' => ['required', 'integer', 'exists:learns,id'],
            'answers'  => ['present', 'array'],
        ]);

        $learn = $action(new LearnSaveData(
            learnId: new LearnId((int) $validated['learn_id']),
            viewerId: new UserId((int) $user->id),
            answers: $validated['answers'],
        ));

        // Доменная сущность Learn не содержит grader_comment (он живёт
        // только в learns и пишется отдельным портом), поэтому читаем
        // его из модели, а не из $learn.
        $graderComment = LearnModel::query()
            ->whereKey($learn->id()->value)
            ->value('grader_comment');

        return response()->json([
            'learn_id'       => $learn->id()?->value,
            'answers'        => $validated['answers'],
            'grader_comment' => is_array($graderComment) ? $graderComment : [],
        ]);
    }

    /**
     * Ученик отправляет своё прохождение на проверку (in_progress → done).
     *
     * body (опционально): { answers: [ { version: int, strokes: [...] }, ... ] }
     *
     * Если answers переданы — они записываются в learns.answers при смене
     * статуса (как при обычном сохранении learn); иначе фиксируются уже
     * автосохранённые ответы.
     *
     * Ответ при успехе — 409 с заголовком `X-Redirect-To: /grade/{id}`
     * (RedirectConflict): строка оценки (learn_grades) заводится здесь же
     * при переходе в done, а клиент уводится на страницу её результата —
     * так же, как StartLearnAction уводит на результат уже пройденного урока.
     */
    public function markDone(
        Request $request,
        int $learn,
        MarkDoneAction $action,
        LearnRepositoryInterface $learns,
    ): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $validated = $request->validate([
            'answers' => ['sometimes', 'array'],
        ]);

        $entity = $action(new MarkDoneData(
            learnId: new LearnId($learn),
            viewerId: new UserId((int) $user->id),
            answers: $validated['answers'] ?? [],
        ));

        // Строка оценки (learn_grades) заводится при переходе в done
        // (MarkDoneAction); учитель проверяет её по /grade/{learn_grades.id}.
        //$gradeId = $learns->findGradeIdByLearnId($entity->id());

        throw new RedirectConflict(
            "/grade/{$learn}",
            "Learn {$learn} sent to review",
        );
    }

    /**
     * Учитель оценивает прохождение своего ученика (done → graded).
     *
     * POST /learns/{learn}/grade
     *
     * body: { grade: number, grader_comment?: array, grade_info?: array }
     * grade 0..1, grader_comment — штрихи, grade_info — оценки по заданиям.
     *
     * Границы:
     *   - право canGrade (+ прохождение в зоне видимости) проверяет GradeLearnAction по ViewerContext;
     *   - оценивать можно только чужое прохождение (не своё) в статусе done;
     *     повторная оценка (уже graded) недоступна.
     *
     * Куда пишется:
     *   - grade / grader_user_id / grade_info — в строку learn_grades;
     *   - grader_comment (штрихи) — в learns.grader_comment (JSONB).
     *
     * Ответ: LearnResource — прохождение со статусом graded и выставленной оценкой.
     *
     * --- Миграция для фронта (grader_comment переехал в learns) ---
     * Контракт запроса НЕ изменился: grader_comment по-прежнему уходит
     * в теле grade-запроса массивом штрихов.
     * Изменилось место ЧТЕНИЯ: комментарий больше не приходит в составе
     * learn_grades (GET /learns/{learn} → grade / learn_grade).
     * Теперь он отдаётся в GET /learns/{learn} отдельным ключом верхнего
     * уровня `grader_comment` (значение из learns; [] если пусто).
     * Что поправить на фронте:
     *   1. читать комментарии из ответа learn-а (ключ `grader_comment`),
     *      а не из `learn_grade.grader_comment`;
     *   2. отправку не трогаем — ключ grader_comment в теле запроса
     *      сохраняет прежнее имя и формат.
     */
    public function grade(Request $request, int $learn, GradeLearnAction $action): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $validated = $request->validate([
            'grade'          => ['required', 'numeric', 'between:0,1'],
            'grader_comment' => ['nullable', 'array'],
            'grade_info'     => ['nullable', 'array'],
        ]);

        $entity = $action(new GradeLearnData(
            learnId: new LearnId($learn),
            viewerId: new UserId((int) $user->id),
            grade: new Grade((float) $validated['grade']),
            comment: $validated['grader_comment'] ?? [],
            gradeInfo: $validated['grade_info'] ?? [],
        ));

        return response()->json(new LearnResource($entity));
    }

    /**
     * Учитель сохраняет штрихи-комментарии к ответам ученика без оценки.
     *
     * POST /learns/{learn}/save-comments
     *
     * body: { grader_comment: array }  // штрихи
     *
     * Пишется в learns.grader_comment (JSONB).
     * Статус прохождения, grade/grader_user_id и строку learn_grades не трогает.
     * Права (canGrade + зона видимости) и запрет чужих прохождений —
     * те же, что в GradeLearnAction (см. SaveLearnCommentsAction).
     * Разрешено для уже начатых прохождений: in_progress, done, graded —
     * чтобы учитель мог оставлять пометки и во время работы ученика,
     * и при проверке, и после выставления оценки.
     *
     * Ответ: LearnResource — прохождение без изменений статуса.
     *
     * --- Миграция для фронта (grader_comment переехал в learns) ---
     * Контракт запроса НЕ изменился: ключ `grader_comment` (массив штрихов)
     * отправляется как раньше.
     * Чтение: комментарий больше не приходит в составе learn_grades;
     * в GET /learns/{learn} он отдаётся отдельным ключом верхнего уровня
     * `grader_comment` ([] если пусто). Фронт должен читать его оттуда,
     * а не из `learn_grade.grader_comment`.
     */
    public function save_comments(Request $request, int $learn, SaveLearnCommentsAction $action): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $validated = $request->validate([
            'grader_comment' => ['nullable', 'array'],
        ]);

        $entity = $action(new SaveCommentsData(
            learnId: new LearnId($learn),
            viewerId: new UserId((int) $user->id),
            comment: $validated['grader_comment'] ?? [],
        ));

        return response()->json(new LearnResource($entity));
    }

    /**
     * Отдельное прохождение урока вне плана в personal-домене ученика
     * (docs/scheduler.md §2.5.7, §2.6).
     *
     * POST /learns/standalone
     * body: { lesson_id: int }
     * Ответ 201: LearnResource (status created, schedule_date = null).
     */
    public function standalone(
        Request $request,
        CreateStandaloneLearnAction $action,
    ): JsonResponse {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $validated = $request->validate([
            'lesson_id' => ['required', 'integer', 'exists:lessons,id'],
        ]);

        $entity = $action->execute(
            new DomainUserId((int) $user->id),
            (int) $validated['lesson_id'],
        );

        return response()->json(new LearnResource($entity), 201);
    }

    /**
     * Учитель назначает/планирует урок ученику.
     *
     * body: { user_id, lesson_id, schedule_date? }
     */
    public function schedule(Request $request, ScheduleLearnAction $action): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $validated = $request->validate([
            'user_id'       => ['required', 'integer', 'exists:users,id'],
            'lesson_id'     => ['required', 'integer', 'exists:lessons,id'],
            'schedule_date' => ['nullable', 'date'],
        ]);

        $scheduleDate = isset($validated['schedule_date']) && $validated['schedule_date'] !== null
            ? new ScheduleDate(Carbon::parse($validated['schedule_date'])->toDateTimeImmutable())
            : null;

        $entity = $action(new ScheduleLearnData(
            viewerId: new UserId((int) $user->id),
            targetUserId: new UserId((int) $validated['user_id']),
            lessonId: new LessonId((int) $validated['lesson_id']),
            scheduleDate: $scheduleDate,
        ));

        return response()->json(new LearnResource($entity), 201);
    }

    /**
     * Учитель отменяет запланированное прохождение (scheduled → created).
     */
    public function cancel(Request $request, int $learn, CancelLearnAction $action): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $entity = $action(new LearnId($learn), new UserId((int) $user->id));

        return response()->json(new LearnResource($entity));
    }

    /**
     * Одно прохождение по id (в рамках контекста смотрящего).
     *
     * Основная часть — в той же проекции, что элемент списка
     * GET /teacher/learns (LearnListResource), но без lesson_id/lesson_title/tax_id,
     * плюс ключи:
     *   - `grade`            — строка learn_grades (с вложенным learn) или null;
     *                          вложенный `grader` заменён ключом `grader_user`:
     *                          проекция User::token() → { id, name, email }
     *                          (name — ФИО из user_data) или null;
     *   - `learn_grade`      — та же строка learn_grades или null;
     *   - `grader_comment`   — штрихи-комментарии преподавателя к ответам
     *                          (learns.grader_comment, [] если пусто);
     *   - `testsWithAnswers` — задания с эталонами и ответами ученика, ровно
     *                          как в MLpregrader (TestsResolver); отдаётся
     *                          всегда, независимо от наличия learn_grades
     *                          ([] если у прохождения нет снапшота).
     */
    public function show(
        Request $request,
        int $learn,
        GetLearnAction $action,
        TestsResolver $testsResolver,
        SnapshotReaderInterface $snapshotReader,
        ListLessonTypesAction $listLessonTypes,
    ): JsonResponse {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        // Проверяет видимость прохождения для смотрящего (scope контекста).
        $action(new LearnId($learn), new UserId((int) $user->id));

        $learnModel = LearnModel::query()
            ->with(['user', 'lesson.taxonomies', 'latestGrade.grader.userData'])
            ->findOrFail($learn);

        $grade = $learnModel->latestGrade;

        // Задания глазами ML-проверки: тот же набор, что уходит в MLpregrader.
        // Отдаём всегда — предварительная оценка ещё может не существовать,
        // а учитель уже должен видеть задания с ответами ученика.
        // Пустой snapshot (learn без заданий) — это [], а не null.
        $testsWithAnswers = $testsResolver->resolveForLearn($learnModel);

        $payload = (new LearnListResource($learnModel))->resolve($request);

        // Для этого ответа владелец — только id/name/email.
        if (is_array($payload['user'] ?? null)) {
            $payload['user'] = array_intersect_key(
                $payload['user'],
                array_flip(['id', 'name', 'email']),
            );
        }

        // Данные урока в ответе не нужны (lesson_title/tax_id), как и сам id урока.
        unset($payload['lesson_id'], $payload['lesson_title'], $payload['tax_id']);

        // `learn_grade` — та же строка, но без вложенного learn
        // (grader_comment живёт в learns, а не в learn_grades).
        $learnGrade = $grade === null ? null : $grade->toArray();

        // `grade` — строка learn_grades + `grader_user` вместо вложенного
        // `grader`: наружу отдаём только проекцию User::token()
        // ({id, name, email}), а не все данные оценившего.
        $gradePayload = $grade === null ? null : array_merge(
            array_diff_key($grade->toArray(), ['grader' => true]),
            ['grader_user' => $grade->grader?->token()],
        );

        return response()->json(array_merge(
            $payload,
            [
                'grade'            => $gradePayload,
                'learn_grade'      => $learnGrade,
                // Штрихи-комментарии преподавателя к ответам ученика.
                'grader_comment'   => $learnModel->grader_comment ?? [],
                'testsWithAnswers' => $testsWithAnswers,
                // Весь снапшот урока по хэшу из learns.lesson_snapshot.
                'lesson_snapshot'  => $this->readSnapshot($learnModel, $snapshotReader),
                // Справочник типов урока (как в GET /learn/snapshot/{learn}).
                'lesson_types'     => array_map(
                    fn (LessonTypeOption $option): array => (new LessonTypeResource($option))->resolve($request),
                    $listLessonTypes(),
                ),
            ],
        ));
    }

    /**
     * Снапшот урока прохождения (JSON по learns.lesson_snapshot) как массив.
     *
     * @return array<string, mixed>|null
     */
    private function readSnapshot(LearnModel $learn, SnapshotReaderInterface $reader): ?array
    {
        $rawHash = (string) $learn->lesson_snapshot;
        if (!preg_match('/^[a-f0-9]{64}$/', $rawHash)) {
            return null;
        }

        $snapshot = json_decode($reader->read(new SnapshotHash($rawHash)), true);

        return is_array($snapshot) ? $snapshot : null;
    }

    /**
     * Прохождения «моих» пользователей (учеников/детей) с фильтрами.
     *
     * GET /teacher/learns
     *
     * Фронт передаёт только нужные параметры; все — необязательные:
     *   - search        — поиск (см. ниже);
     *   - status[]      — фильтр по статусам: created|scheduled|in_progress|done|graded
     *                     (можно несколько: ?status[]=done&status[]=graded);
     *   - lesson_id     — только прохождения конкретного урока;
     *   - date_from     — created_at >= (ISO-8601);
     *   - date_to       — created_at <= (ISO-8601);
     *   - include_archived — true, чтобы показать архив (учитывается только
     *                     для teacher/methodologist/headteacher);
     *   - page          — страница, с 1 (по умолчанию 1);
     *   - per_page      — размер страницы 1..100 (по умолчанию 20).
     *
     * Поиск (?search=) работает по приоритету:
     *   1. если ввели число — по id прохождения / id урока / id ученика
     *      (если по числу ничего не найдено — переход к шагам 2–3);
     *   2. по ФИО ученика (имя, фамилия, отчество — подстрока) и email
     *      (только полное совпадение);
     *   3. по названию (title) и описанию (description) урока —
     *      каждое слово запроса должно встретиться.
     *
     * Ответ:
     *   { data: LearnResource[], meta: { current_page, per_page, total, last_page, has_more_pages } }
     *
     * Примеры:
     *   GET /teacher/learns?search=Иван
     *   GET /teacher/learns?status[]=done&page=2&per_page=50
     *   GET /teacher/learns?search=123&lesson_id=10
     */
    public function teacherLearns(
        Request $request,
        ListLearnsAction $action,
        ContextResolverInterface $contextResolver,
    ): JsonResponse {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $viewerId = new UserId((int) $user->id);
        $context = $contextResolver->resolve($viewerId);

        $filter = $this->buildListFilter($request, $context);

        $page = $action($viewerId, $filter);

        return response()->json([
            'data' => LearnListResource::collection($page->items)->resolve($request),
            'meta' => [
                'current_page' => $page->page,
                'per_page'    => $page->perPage,
                'total'       => $page->total,
                'last_page'   => $page->lastPage(),
                'has_more_pages' => $page->hasMorePages(),
            ],
        ]);
    }

    /**
     * Список учеников учителя с агрегатами.
     *
     * GET /teacher/students?search=...&page=1&per_page=20
     */
    public function teacherStudents(
        Request $request,
        ListTeacherStudentsAction $action,
    ): JsonResponse {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $search = $request->query('search');
        $page = max(1, (int) $request->integer('page', 1));
        $perPage = max(1, min((int) $request->integer('per_page', 20), 100));

        $result = $action(
            new UserId((int) $user->id),
            is_string($search) ? $search : null,
            $page,
            $perPage,
        );

        return response()->json([
            'data' => array_map(
                static fn (\App\Application\Learn\DTOs\StudentSummary $s): array => [
                    'id'             => $s->id,
                    'name'           => $s->name,
                    'email'          => $s->email,
                    'learns_count'   => $s->learnsCount,
                    'in_progress'    => $s->inProgress,
                    'awaiting_grade' => $s->awaitingGrade,
                    'graded'         => $s->graded,
                    'avg_score'      => $s->avgScore,
                ],
                $result->items,
            ),
            'meta' => [
                'current_page'   => $result->page,
                'per_page'       => $result->perPage,
                'total'          => $result->total,
                'last_page'      => $result->lastPage(),
                'has_more_pages' => $result->hasMorePages(),
            ],
        ]);
    }

    /**
     * Прохождения детей родителя (read-only).
     *
     * GET /parent/learns?status[]=...&lesson_id=...&page=...&per_page=...
     */
    public function parentLearns(
        Request $request,
        ListParentLearnsAction $action,
        ContextResolverInterface $contextResolver,
    ): JsonResponse {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $viewerId = new UserId((int) $user->id);
        $context = $contextResolver->resolve($viewerId);

        $filter = $this->buildListFilter($request, $context);

        $page = $action($viewerId, $filter);

        return response()->json([
            'data' => array_map(
                fn (LearnEntity $e): array => (new LearnResource($e))->resolve($request),
                $page->items,
            ),
            'meta' => [
                'current_page' => $page->page,
                'per_page'    => $page->perPage,
                'total'       => $page->total,
                'last_page'   => $page->lastPage(),
                'has_more_pages' => $page->hasMorePages(),
            ],
        ]);
    }

    /**
     * Список детей родителя с агрегатами.
     *
     * GET /parent/children?search=...&page=1&per_page=20
     */
    public function parentChildren(
        Request $request,
        ListParentChildrenAction $action,
    ): JsonResponse {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $search = $request->query('search');
        $page = max(1, (int) $request->integer('page', 1));
        $perPage = max(1, min((int) $request->integer('per_page', 20), 100));

        $result = $action(
            new UserId((int) $user->id),
            is_string($search) ? $search : null,
            $page,
            $perPage,
        );

        return response()->json([
            'data' => array_map(
                static fn (\App\Application\Learn\DTOs\StudentSummary $s): array => [
                    'id'             => $s->id,
                    'name'           => $s->name,
                    'email'          => $s->email,
                    'learns_count'   => $s->learnsCount,
                    'in_progress'    => $s->inProgress,
                    'awaiting_grade' => $s->awaitingGrade,
                    'graded'         => $s->graded,
                    'avg_score'      => $s->avgScore,
                ],
                $result->items,
            ),
            'meta' => [
                'current_page'   => $result->page,
                'per_page'       => $result->perPage,
                'total'          => $result->total,
                'last_page'      => $result->lastPage(),
                'has_more_pages' => $result->hasMorePages(),
            ],
        ]);
    }

    /**
     * Собирает LearnListFilter из query-параметров.
     */
    private function buildListFilter(Request $request, \App\Application\Learn\Context\ViewerContext $context): LearnListFilter
    {
        $statuses = [];
        foreach ((array) $request->input('status', []) as $raw) {
            $status = LearnStatus::tryFrom((string) $raw);
            if ($status !== null) {
                $statuses[] = $status;
            }
        }

        $lessonId = $request->integer('lesson_id');
        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');
        $search = $request->query('search');

        // Архив видят только кураторы (teacher/methodologist/headteacher);
        // родитель — read-only и никогда не видит архив.
        $canSeeArchived = $context->hasRole(ViewerRole::Teacher)
            || $context->hasRole(ViewerRole::Methodologist)
            || $context->hasRole(ViewerRole::Headteacher);
        $includeArchived = $canSeeArchived && $request->boolean('include_archived');

        return new LearnListFilter(
            statuses: $statuses,
            lessonId: $lessonId > 0 ? new LessonId($lessonId) : null,
            dateFrom: $dateFrom !== null ? Carbon::parse($dateFrom)->toDateTimeImmutable() : null,
            dateTo: $dateTo !== null ? Carbon::parse($dateTo)->toDateTimeImmutable() : null,
            page: max(1, (int) $request->integer('page', 1)),
            perPage: max(1, min((int) $request->integer('per_page', 20), 100)),
            includeArchived: $includeArchived,
            search: is_string($search) ? $search : null,
        );
    }
}
