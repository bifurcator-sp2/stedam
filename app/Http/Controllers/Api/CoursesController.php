<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Course\Actions\CreateCourseAction;
use App\Application\Course\Actions\DeleteCourseAction;
use App\Application\Course\Actions\EditCourseHeaderAction;
use App\Application\Course\Actions\ListCoursesAction;
use App\Application\Course\Actions\ListPublicCourseCatalogAction;
use App\Application\Course\DTOs\PublicCoursePlan;
use App\Application\Course\Context\CourseViewerContext;
use App\Application\Course\Context\CourseViewerRole;
use App\Application\Course\Exceptions\CourseAccessDenied;
use App\Application\Course\Exceptions\CourseNotFound;
use App\Application\Course\Ports\CourseRepositoryInterface;
use App\Application\Course\Ports\LessonReaderInterface;
use App\Application\Learn\Services\LessonContentAccess;
use App\Domain\Course\Entities\Course;
use App\Domain\Course\ValueObjects\CourseDescription;
use App\Domain\Course\ValueObjects\CourseId;
use App\Domain\Course\ValueObjects\CourseTitle;
use App\Domain\Course\ValueObjects\Locale;
use App\Domain\Course\ValueObjects\TaxonomyId;
use App\Domain\Course\ValueObjects\ThresholdMultiplier;
use App\Domain\Course\ValueObjects\UserId;
use App\Http\Resources\CourseResource;
use App\Http\Resources\PublicCoursePlanResource;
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
        private LessonReaderInterface $lessonReader,
        private LessonContentAccess $lessonContentAccess,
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
     * GET /api/courses/student-courses — каталог экземпляров опубликованных
     * курсов, стоящих в расписаниях публичных (group.teacher) доменов, а также
     * опубликованных платформенных курсов без действующего публичного плана.
     *
     * Строка ответа — plane_schedules.id: один курс может быть представлен
     * несколькими потоками, каждый со своим преподавателем, датой старта и
     * признаками записи текущего пользователя. У платформенного курса без
     * плана plane_schedule_id/date_from равны null. Поиск/фильтры/пагинация —
     * в том же формате, что у index().
     *
     * Метод назван snake_case, потому что так на него ссылается маршрут
     * в routes/api.php.
     */
    public function student_courses(Request $request, ListPublicCourseCatalogAction $action): JsonResponse
    {
        $validated = $request->validate([
            'tax_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $perPage = max(1, min((int) ($validated['per_page'] ?? 20), 100));
        $page = max(1, (int) ($validated['page'] ?? 1));

        /** @var User $user */
        $user = $request->user();

        $paginator = $action->execute(
            viewerId: new UserId((int) $user->id),
            taxId: isset($validated['tax_id']) ? new TaxonomyId((int) $validated['tax_id']) : null,
            search: $validated['search'] ?? null,
            page: $page,
            perPage: $perPage,
        );

        return response()->json([
            'data' => array_map(
                static fn (PublicCoursePlan $plan): array => (new PublicCoursePlanResource($plan))->resolve($request),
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

    /**
     * Общий листинг курсов: валидация query, вызов Action и сборка ответа.
     * Используется GET /api/courses (index); student-courses — отдельный
     * каталог экземпляров планов, см. student_courses().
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

    public function show(Request $request, int $courseId): JsonResponse
    {
        $viewer = $this->contextResolver->resolve();
        $course = $this->findCourseOrFail($courseId);

        $this->assertCanView($viewer, $course);

        $resource = $this->courseResource($course);
        $user = $request->user();

        // Ученик (и родитель) не должен видеть в составе курса уроки,
        // по которым ещё нет learn даже в виде превью.
        if ($user !== null) {
            $roles = $user->getRoleNames()->all();
            $isOwner = $course->userId()?->value === (int) $user->id;

            if (!$this->lessonContentAccess->isStaff($roles)
                && ($this->lessonContentAccess->isStudent($roles) || !$isOwner)
            ) {
                $lessonIds = [];
                foreach ($course->themes() as $theme) {
                    foreach ($theme->lessons() as $lesson) {
                        $lessonIds[] = $lesson->lessonId()->value;
                    }
                }

                $resource = $resource->withVisibleLessonIds(
                    $this->lessonContentAccess->accessibleLessonIds(
                        (int) $user->id,
                        $roles,
                        $lessonIds,
                    ),
                );
            }
        }

        return response()->json([
            ...$resource->resolve($request),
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
            'tax_id' => ['nullable', 'integer'],
            // null = системный курс (только admin); отсутствие ключа = себе.
            'user_id' => ['nullable', 'integer'],
            // Метку platform ставит только admin / пользователь с ролью
            // platform; проверка — в CreateCourseAction.
            'platform' => ['sometimes', 'boolean'],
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
            taxId: isset($validated['tax_id']) ? new TaxonomyId((int) $validated['tax_id']) : null,
            platform: (bool) ($validated['platform'] ?? false),
        );

        // JSON_PRESERVE_ZERO_FRACTION: дробные значения должны оставаться
        // float в JSON, а не превращаться в int.
        return response()->json($this->courseResource($course), 201, [], JSON_PRESERVE_ZERO_FRACTION);
    }

    public function update(int $courseId, Request $request, EditCourseHeaderAction $action): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'min:1', 'max:255'],
            'description' => ['sometimes', 'string', 'min:1', 'max:5000'],
            'locale' => ['sometimes', 'string', 'max:8', 'regex:/^[a-z]{2}(-[A-Z]{2})?$/'],
            'threshold_multipler' => ['sometimes', 'numeric', 'gt:0'],
            'tax_id' => ['sometimes', 'nullable', 'integer'],
            // Опубликованный курс правится только снятием публикации.
            'published' => ['sometimes', 'boolean'],
            // Метка платформенного курса: только admin / роль platform.
            'platform' => ['sometimes', 'boolean'],
            // Состав: полное состояние. Пустой массив — удалить все темы.
            'themes' => ['sometimes', 'array'],
            'themes.*.id' => ['nullable', 'integer'],
            'themes.*.title' => ['required', 'string', 'min:1', 'max:255'],
            'themes.*.lessons' => ['sometimes', 'array'],
            'themes.*.lessons.*' => ['integer'],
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
            taxId: isset($validated['tax_id']) ? new TaxonomyId((int) $validated['tax_id']) : null,
            // Передали ключ (даже null) — значит, хотим сменить таксономию.
            changeTaxonomy: $request->has('tax_id'),
            published: array_key_exists('published', $validated)
                ? (bool) $validated['published']
                : null,
            platform: array_key_exists('platform', $validated)
                ? (bool) $validated['platform']
                : null,
            themes: array_key_exists('themes', $validated)
                ? array_map(
                    static fn (array $theme): array => [
                        'id' => $theme['id'] ?? null,
                        'title' => $theme['title'],
                        'lessons' => $theme['lessons'] ?? [],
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
    // Внутреннее
    // ------------------------------------------------------------------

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
     * Записан ли смотрящий или наблюдаемый им ученик на план этого курса
     * (plane_schedules_users). Запись — единственный источник доступа
     * student/parent к чужому курсу.
     */
    private function isAssignedToScope(CourseViewerContext $viewer, CourseId $courseId): bool
    {
        foreach ($viewer->studentScopeIds() as $studentId) {
            if ($this->courses->isAssignedToStudent($courseId, $studentId)) {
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
            'see_progress' => $seesProgress,
            'manage_platform' => $viewer->canManagePlatform(),
        ];
    }
}
