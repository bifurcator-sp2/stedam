<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Course\Actions\AssignCourseAction;
use App\Application\Course\Actions\CreateCourseAction;
use App\Application\Course\Actions\DeleteCourseAction;
use App\Application\Course\Actions\EditCourseHeaderAction;
use App\Application\Course\Actions\ListCoursesAction;
use App\Application\Course\Actions\RecalculateCourseAction;
use App\Application\Course\Actions\RecalculateCourseForAllAction;
use App\Application\Course\Actions\UnassignCourseAction;
use App\Application\Course\Context\CourseViewerContext;
use App\Application\Course\Context\CourseViewerRole;
use App\Application\Course\Exceptions\CourseAccessDenied;
use App\Application\Course\Exceptions\CourseNotFound;
use App\Application\Course\Ports\CourseAssignmentRepositoryInterface;
use App\Application\Course\Ports\CourseRepositoryInterface;
use App\Application\Course\Ports\LessonReaderInterface;
use App\Domain\Course\Entities\Course;
use App\Domain\Course\Entities\CourseAssignment;
use App\Domain\Course\ValueObjects\CourseDescription;
use App\Domain\Course\ValueObjects\CourseId;
use App\Domain\Course\ValueObjects\CourseTitle;
use App\Domain\Course\ValueObjects\Locale;
use App\Domain\Course\ValueObjects\TaxonomyId;
use App\Domain\Course\ValueObjects\ThresholdMultiplier;
use App\Domain\Course\ValueObjects\TimeGapMultiplier;
use App\Domain\Course\ValueObjects\UserId;
use App\Http\Resources\CourseResource;
use App\Infrastructure\Course\Context\EloquentCourseContextResolver;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * HTTP-слой домена Courses. Контракт — docs/course-api-spec.md.
 *
 * Правило: контроллер только валидирует ввод, собирает VO и вызывает Action.
 * Никакой бизнес-логики — права проверяются внутри Actions, чтобы HTTP и
 * CLI (команды, очереди) подчинялись одному правилу.
 *
 * Замечание про видимость: Actions проверяют права на МУТАЦИЮ. Проверка
 * «видит ли курс» — забота этого слоя (CourseViewerContext::canView),
 * потому что без неё детальный GET отдал бы чужой курс любому учителю.
 */
final readonly class CoursesController
{
    public function __construct(
        private EloquentCourseContextResolver $contextResolver,
        private CourseRepositoryInterface $courses,
        private CourseAssignmentRepositoryInterface $assignments,
        private LessonReaderInterface $lessonReader,
    ) {}

    // ------------------------------------------------------------------
    // Листинг и детальный курс
    // ------------------------------------------------------------------

    /**
     * Пагинация — как в LessonController::list(): simplePaginate из порта,
     * без подсчёта total. Клиент листает по has_more_pages, а не last_page.
     */
    public function index(Request $request, ListCoursesAction $action): JsonResponse
    {
        return $this->courseListing($request, $action, $this->contextResolver->resolve());
    }

    /**
     * GET /api/courses/student-courses — курсы, на которые текущий
     * пользователь подписан как ученик (его назначения).
     *
     * Формат ответа, фильтры (tax_id, search) и пагинация — ровно как у
     * index(): общий код в courseListing(). Отличие одно: смотрящий
     * принудительно считается учеником, даже если у пользователя есть
     * более сильная роль (teacher/admin/headteacher). Поэтому список
     * содержит только назначения — без «своих» курсов и без системных,
     * которые пользователю не назначены.
     *
     * Метод назван snake_case, потому что так на него ссылается маршрут
     * в routes/api.php.
     */
    public function student_courses(Request $request, ListCoursesAction $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->courseListing(
            $request,
            $action,
            CourseViewerContext::student(new UserId((int) $user->id)),
        );
    }

    /**
     * Общий листинг курсов: валидация query, вызов Action и сборка ответа.
     *
     * Вынесен из index(), чтобы student_courses() отдавал ровно тот же
     * формат и тот же поиск, а не свою копию контракта.
     */
    private function courseListing(
        Request $request,
        ListCoursesAction $action,
        CourseViewerContext $viewer,
    ): JsonResponse {
        $validated = $request->validate([
            'tax_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $perPage = max(1, min((int) ($validated['per_page'] ?? 20), 100));
        $page = max(1, (int) ($validated['page'] ?? 1));

        $paginator = $action->execute(
            viewer: $viewer,
            taxId: isset($validated['tax_id']) ? new TaxonomyId((int) $validated['tax_id']) : null,
            search: $validated['search'] ?? null,
            page: $page,
            perPage: $perPage,
        );

        return response()->json([
            'data' => array_map(
                static fn (Course $course): array => (new CourseResource($course, withThemes: false))->resolve($request),
                $paginator->items(),
            ),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'has_more_pages' => $paginator->hasMorePages(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    public function show(int $courseId): JsonResponse
    {
        $viewer = $this->contextResolver->resolve();
        $course = $this->findCourseOrFail($courseId);

        $this->assertCanView($viewer, $course);

        return response()->json([
            ...$this->courseResource($course)->resolve(request()),
            'can' => $this->permissions($viewer, $course),
        ]);
    }

    // ------------------------------------------------------------------
    // Жизненный цикл курса
    // ------------------------------------------------------------------

    public function store(Request $request, CreateCourseAction $action): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'min:1', 'max:255'],
            'description' => ['required', 'string', 'min:1', 'max:5000'],
            // Границы — как у VO Locale (xx или xx-XX, до 8 символов), иначе
            // пользователь получил бы 422 домена вместо ошибок валидации.
            'locale' => ['required', 'string', 'max:8', 'regex:/^[a-z]{2}(-[A-Z]{2})?$/'],
            // Множитель базового порога типа урока: строго положительное число.
            'threshold_multipler' => ['required', 'numeric', 'gt:0'],
            // Множитель паузы между уроками: 0.0..100.0 (0 — без паузы).
            'time_gap_multipler' => ['required', 'numeric', 'min:0', 'max:100'],
            'tax_id' => ['nullable', 'integer'],
            // null = системный курс (только admin); отсутствие ключа = себе.
            'user_id' => ['nullable', 'integer'],
        ]);

        $viewer = $this->contextResolver->resolve();

        // Ключ есть и равен null → осознанный запрос системного курса.
        // Ключа нет → курс создаётся себе.
        $ownerId = $request->has('user_id') && $request->input('user_id') === null
            ? null
            : new UserId((int) ($validated['user_id'] ?? $viewer->userId()?->value ?? 0));

        $course = $action->execute(
            viewer: $viewer,
            ownerId: $ownerId,
            title: new CourseTitle($validated['title']),
            description: new CourseDescription($validated['description']),
            locale: new Locale($validated['locale']),
            thresholdMultiplier: new ThresholdMultiplier((float) $validated['threshold_multipler']),
            timeGapMultiplier: new TimeGapMultiplier((float) $validated['time_gap_multipler']),
            taxId: isset($validated['tax_id']) ? new TaxonomyId((int) $validated['tax_id']) : null,
        );

        // JSON_PRESERVE_ZERO_FRACTION: коэффициенты (0.0, 100.0) должны
        // оставаться float в JSON, а не превращаться в int.
        return response()->json($this->courseResource($course), 201, [], JSON_PRESERVE_ZERO_FRACTION);
    }

    public function update(int $courseId, Request $request, EditCourseHeaderAction $action): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'min:1', 'max:255'],
            'description' => ['sometimes', 'string', 'min:1', 'max:5000'],
            'locale' => ['sometimes', 'string', 'max:8', 'regex:/^[a-z]{2}(-[A-Z]{2})?$/'],
            'threshold_multipler' => ['sometimes', 'numeric', 'gt:0'],
            'time_gap_multipler' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'tax_id' => ['sometimes', 'nullable', 'integer'],
            // Опубликованный курс правится только снятием публикации.
            'published' => ['sometimes', 'boolean'],
            // Состав: полное состояние. Пустой массив — удалить все темы.
            'themes' => ['sometimes', 'array'],
            'themes.*.id' => ['nullable', 'integer'],
            'themes.*.title' => ['required', 'string', 'min:1', 'max:255'],
            'themes.*.lessons' => ['sometimes', 'array'],
            'themes.*.lessons.*' => ['integer'],
            // Необязательный клиентский time_gap на случай, если тип урока
            // не найден в справочнике: уроки адресуются id.
            'themes.*.time_gaps' => ['sometimes', 'array'],
            'themes.*.time_gaps.*' => ['integer', 'min:0'],
        ]);

        $course = $action->execute(
            viewer: $this->contextResolver->resolve(),
            courseId: new CourseId($courseId),
            title: isset($validated['title']) ? new CourseTitle($validated['title']) : null,
            description: isset($validated['description'])
                ? new CourseDescription($validated['description'])
                : null,
            locale: isset($validated['locale']) ? new Locale($validated['locale']) : null,
            thresholdMultiplier: isset($validated['threshold_multipler'])
                ? new ThresholdMultiplier((float) $validated['threshold_multipler'])
                : null,
            timeGapMultiplier: isset($validated['time_gap_multipler'])
                ? new TimeGapMultiplier((float) $validated['time_gap_multipler'])
                : null,
            taxId: isset($validated['tax_id']) ? new TaxonomyId((int) $validated['tax_id']) : null,
            // Передали ключ (даже null) — значит, хотим сменить таксономию.
            changeTaxonomy: $request->has('tax_id'),
            published: array_key_exists('published', $validated)
                ? (bool) $validated['published']
                : null,
            themes: array_key_exists('themes', $validated)
                ? array_map(
                    static fn (array $theme): array => [
                        'id' => $theme['id'] ?? null,
                        'title' => $theme['title'],
                        'lessons' => $theme['lessons'] ?? [],
                        'time_gaps' => $theme['time_gaps'] ?? [],
                    ],
                    $validated['themes'],
                )
                : null,
        );

        return response()->json($this->courseResource($course), 200, [], JSON_PRESERVE_ZERO_FRACTION);
    }

    public function destroy(int $courseId, DeleteCourseAction $action): JsonResponse
    {
        $action->execute(
            viewer: $this->contextResolver->resolve(),
            courseId: new CourseId($courseId),
        );

        return response()->json(null, 204);
    }

    // ------------------------------------------------------------------
    // Назначения
    // ------------------------------------------------------------------

    /**
     * GET /api/courses/{courseId}/assignments?search=&page=&per_page=
     * — ученики, назначенные на курс, с поиском и пагинацией.
     *
     * Фронт:
     *   await api.get(`/api/courses/${courseId}/assignments`,
     *     { params: { search, page, per_page } })
     *
     * Права: автор курса ИЛИ роль с полным доступом (admin/methodologist/
     * headteacher) — иначе 403 course_access_denied.
     *
     * Поиск и пагинация — как у GET /api/users (`CommunityController::users`):
     *   - `search` пустой или < 3 символов — без поиска;
     *   - `search` = число — поиск по id ученика;
     *   - `search` строка ≥ 3 символов — полное совпадение по email и
     *     вхождения по ФИО;
     *   - `page`/`per_page` — simple-пагинация, `per_page` в 1..100.
     * Ответ 200: `{ data: CourseAssignment[], meta: {...} }` (meta — как в
     * GET /users), см. §1.3.
     */
    public function assignments(int $courseId, Request $request): JsonResponse
    {
        $viewer = $this->contextResolver->resolve();
        $course = $this->findCourseOrFail($courseId);
        // Прогресс учеников видят автор курса и роли с полным доступом.
        if (! $viewer->canEdit($course->userId()) && ! $viewer->seesEverything()) {
            throw CourseAccessDenied::edit($courseId);
        }

        $page = max(1, $request->integer('page', 1));
        $perPage = max(1, min($request->integer('per_page', 20), 100));

        [$search, $searchById] = $this->buildSearch($request->query('search'));

        $result = $this->assignments->paginateByCourse(
            new CourseId($courseId),
            $search,
            $searchById,
            $page,
            $perPage,
        );

        // Ученики страницы — одним запросом по всем student_id (см. usersById).
        $users = $this->usersById(array_map(
            static fn (CourseAssignment $assignment): int => $assignment->studentId()->value,
            $result->items,
        ));

        $items = array_map(
            fn (CourseAssignment $assignment): array => $this->assignmentResponse(
                $assignment,
                $users[$assignment->studentId()->value] ?? null,
            ),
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

    /**
     * POST /api/courses/{courseId}/assignments — назначить курс группе учеников.
     *
     * Единственный сценарий — массовый, даже для одного ученика id приходит
     * в массиве.
     *
     * Фронт:
     *   await api.post(`/api/courses/${courseId}/assignments`,
     *     { students: studentIds }) // studentIds: number[]
     *
     * Тело: { "students": [42, 43, 44] }
     * Права: canAssign (роль ≥ teacher, курс виден) — иначе 403.
     * Ответ 201: CourseAssignment[] (в порядке students). Ошибки:
     * 422 — пустой students / неверный элемент; 404 course_not_found;
     * 409 course_already_assigned — хотя бы одна пара (курс, ученик) уже
     * есть (всё назначение откатывается атомарно).
     *
     * Назначение — только факт: прохождения уроков здесь НЕ создаются.
     */
    public function assign(int $courseId, Request $request, AssignCourseAction $action): JsonResponse
    {
        $validated = $request->validate([
            'students' => ['required', 'array', 'min:1'],
            'students.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);

        $assignments = $action->execute(
            viewer: $this->contextResolver->resolve(),
            courseId: new CourseId($courseId),
            studentIds: array_map(
                static fn (int $id): UserId => new UserId($id),
                array_map('intval', $validated['students']),
            ),
        );

        $users = $this->usersById(array_map(
            static fn (CourseAssignment $a): int => $a->studentId()->value,
            $assignments,
        ));

        return response()->json([
            'data' => array_map(
                fn (CourseAssignment $assignment): array => $this->assignmentResponse(
                    $assignment,
                    $users[$assignment->studentId()->value] ?? null,
                ),
                $assignments,
            ),
        ], 201);
    }

    /**
     * DELETE /api/courses/{courseId}/assignments/{studentId} — снять назначение.
     *
     * Фронт:
     *   await api.delete(`/api/courses/${courseId}/assignments/${studentId}`)
     *
     * {studentId} — id ученика, не id назначения (назначение однозначно
     * определяется парой курс+ученик).
     * Права: canAssign (как у assign) — иначе 403.
     * Ответ 204: пустое тело. Ошибки: 404 course_not_found (курс или
     * назначение не найдены).
     *
     * Снятие удаляет только НЕ начатые прохождения; начатые/сданные остаются.
     */
    public function unassign(int $courseId, int $studentId, UnassignCourseAction $action): JsonResponse
    {
        $action->execute(
            viewer: $this->contextResolver->resolve(),
            courseId: new CourseId($courseId),
            studentId: new UserId($studentId),
        );

        return response()->json(null, 204);
    }

    // ------------------------------------------------------------------
    // Пересчёт
    // ------------------------------------------------------------------

    public function recalculate(
        int $courseId,
        int $studentId,
        RecalculateCourseAction $action,
    ): JsonResponse {
        $assignment = $action->execute(
            viewer: $this->contextResolver->resolve(),
            courseId: new CourseId($courseId),
            studentId: new UserId($studentId),
        );

        $user = $this->usersById([$studentId])[$studentId] ?? null;

        return response()->json($this->assignmentResponse($assignment, $user));
    }

    /**
     * Пересчёт синхронный: к моменту ответа все назначения уже обновлены.
     * Поэтому 200 с числом обработанных, а не 202 «запланировано» —
     * иначе клиент не отличит поставленную в очередь задачу от выполненной.
     */
    public function recalculateAll(int $courseId, RecalculateCourseForAllAction $action): JsonResponse
    {
        $processed = $action->execute(
            viewer: $this->contextResolver->resolve(),
            courseId: new CourseId($courseId),
        );

        return response()->json(['processed' => $processed]);
    }

    // ------------------------------------------------------------------
    // Внутреннее
    // ------------------------------------------------------------------

    /**
     * Разбор query-параметра `search` — ровно как в GET /users.
     *
     * Пустая строка или строка короче 3 символов — «поиска нет» (null).
     * Число → поиск по id ученика. Строка ≥ 3 символов → полное совпадение
     * по email и вхождения по ФИО.
     *
     * @return array{0: ?string, 1: bool} [search, searchById]
     */
    private function buildSearch(mixed $raw): array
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

        if (mb_strlen($search) < 3) {
            return [null, false];
        }

        return [$search, false];
    }

    /**
     * Элемент назначения: поля CourseAssignmentResource (§1.3) плюс `label`
     * и расшифровка `user` (ФИО/email ученика — как в GET /users).
     *
     * @return array<string, mixed>
     */
    private function assignmentResponse(CourseAssignment $assignment, ?User $user = null): array
    {
        $studentId = $assignment->studentId()->value;
        $fullName = $user?->getFullName();

        return [
            'id' => $assignment->id()?->value,
            'course_id' => $assignment->courseId()->value,
            'student_id' => $studentId,
            'label' => '$user',
            'user' => [
                'id' => $studentId,
                'first_name' => $user?->userData?->first_name,
                'last_name' => $user?->userData?->last_name,
                'middle_name' => $user?->userData?->middle_name,
                'full_name' => $fullName,
                'email' => $user?->email,
            ],
            'assigned_by' => $assignment->assignedBy()->value,
            'completion' => $assignment->completion()->value,
            'grade' => $assignment->grade()->value,
            'created_at' => $assignment->createdAt()->format(DATE_ATOM),
        ];
    }

    /**
     * Ученики по их id, проиндексированные по id.
     *
     * Один запрос по всем student_id (без N+1). ФИО — из профиля (user_data),
     * иначе короткое users.name.
     *
     * @param list<int> $ids
     * @return array<int, User>
     */
    private function usersById(array $ids): array
    {
        return User::query()
            ->with('userData')
            ->whereIn('id', array_values(array_unique($ids)))
            ->get()
            ->keyBy('id')
            ->all();
    }

    private function findCourseOrFail(int $courseId): Course
    {
        return $this->courses->findById(new CourseId($courseId))
            ?? throw CourseNotFound::withId($courseId);
    }

    /**
     * Единая форма ответа курса для GET/POST/PATCH/PUT.
     *
     * Карточки уроков (код типа, название, описание, сложность) читаются
     * одним батч-запросом по всем урокам состава — не N+1 на урок.
     */
    private function courseResource(Course $course): CourseResource
    {
        $lessonIds = [];

        foreach ($course->themes() as $theme) {
            foreach ($theme->lessons() as $lesson) {
                $lessonIds[] = $lesson->lessonId();
            }
        }

        return new CourseResource(
            $course,
            lessonSummaries: $this->lessonReader->summariesOf($lessonIds),
        );
    }

    private function assertCanView(CourseViewerContext $viewer, Course $course): void
    {
        $courseId = $course->id() ?? throw CourseNotFound::withId(0);

        // Назначение проверяем ДО canView(): системный курс студент видит
        // только если он ему назначен (§13.2, вопрос №22 спеки).
        if ($this->isAssignedToScope($viewer, $courseId)) {
            if ($viewer->canView($course->userId(), isAssigned: true)) {
                return;
            }
        }

        if ($viewer->canView($course->userId())) {
            return;
        }

        throw CourseAccessDenied::view($courseId->value);
    }

    /**
     * Назначен ли курс смотрящему или наблюдаемому им ученику (родитель →
     * дети). Назначение — единственный источник доступа student/parent
     * к чужому курсу.
     */
    private function isAssignedToScope(CourseViewerContext $viewer, CourseId $courseId): bool
    {
        foreach ($viewer->studentScopeIds() as $studentId) {
            if ($this->assignments->exists($courseId, $studentId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Флаги для UI: чтобы фронт не дублировал матрицу прав (§1.4).
     *
     * @return array<string, bool>
     */
    private function permissions(CourseViewerContext $viewer, Course $course): array
    {
        $isAssigned = $course->id() !== null && $this->isAssignedToScope($viewer, $course->id());

        // Прогресс видит автор курса, роли с полным доступом и наблюдатель
        // (родитель — по назначению ребёнка, ученик — по своему).
        $seesProgress = $viewer->canEdit($course->userId())
            || $viewer->seesEverything()
            || ($isAssigned && ($viewer->isStudentView() || $viewer->role() === CourseViewerRole::Parent));

        return [
            'edit' => $viewer->canEdit($course->userId()),
            'delete' => $viewer->canEdit($course->userId()),
            // Назначенный системный курс ученику виден — но не «назначаем»:
            // canAssign() для student/parent и так false.
            'assign' => $viewer->canAssign() && $viewer->canView($course->userId(), isAssigned: $isAssigned),
            'see_progress' => $seesProgress,
        ];
    }
}
