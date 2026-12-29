<?php

declare(strict_types=1);

namespace App\Infrastructure\Course\Persistence;

use App\Application\Course\Ports\CourseRepositoryInterface;
use App\Domain\Course\Entities\Course;
use App\Domain\Course\Entities\CourseLesson;
use App\Domain\Course\Entities\CourseTheme;
use App\Domain\Course\ValueObjects\CourseDescription;
use App\Domain\Course\ValueObjects\CourseId;
use App\Domain\Course\ValueObjects\CourseThemeId;
use App\Domain\Course\ValueObjects\CourseTitle;
use App\Domain\Course\ValueObjects\LessonId;
use App\Domain\Course\ValueObjects\Locale;
use App\Domain\Course\ValueObjects\NextLessonThreshold;
use App\Domain\Course\ValueObjects\TaxonomyId;
use App\Domain\Course\ValueObjects\ThresholdMultiplier;
use App\Domain\Course\ValueObjects\UserId;
use App\Models\Course as CourseModel;
use App\Models\CourseTheme as ThemeModel;
use App\Models\CourseThemeLesson as ThemeLessonModel;
use App\Models\LessonType;
use DateTimeImmutable;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Paginator as ConcretePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Eloquent-репозиторий агрегата Course.
 *
 * Стратегия сохранения — «снеси и восстанови» для подчинённых коллекций
 * (темы и уроки): агрегат уже нормализован (order 1..N без дыр), поэтому
 * проще удалить отсутствующие строки и сделать upsert по оставшимся, чем
 * вычислять минимальный дифф. Тем и уроков в курсе немного (десятки).
 *
 * Всё в одной транзакции: частично сохранённого состава быть не должно.
 */
final readonly class EloquentCourseRepository implements CourseRepositoryInterface
{
    public function findById(CourseId $courseId): ?Course
    {
        $model = CourseModel::query()
            ->with([
                'themes' => fn ($q) => $q->orderBy('order'),
                'themes.lessons' => fn ($q) => $q->orderBy('order'),
            ])
            ->find($courseId->value);

        return $model === null ? null : $this->toDomain($model);
    }

    public function save(Course $course): Course
    {
        return DB::transaction(function () use ($course): Course {
            $model = $this->persistHeader($course);

            $this->persistThemes($model, $course);

            return $this->toDomain($model->fresh([
                'themes' => fn ($q) => $q->orderBy('order'),
                'themes.lessons' => fn ($q) => $q->orderBy('order'),
            ]) ?? $model);
        });
    }

    public function delete(CourseId $courseId): void
    {
        CourseModel::query()->whereKey($courseId->value)->delete();
    }

    public function listForOwner(
        ?UserId $ownerId,
        ?TaxonomyId $taxId,
        ?string $search,
        bool $includeSystem,
        bool $allOwners = false,
        int $page = 1,
        int $perPage = 20,
    ): Paginator {
        $query = CourseModel::query();

        if ($allOwners) {
            // Смотрящий видит всё (admin/methodologist/headteacher) — без фильтра.
        } elseif ($ownerId !== null) {
            if ($includeSystem) {
                $query->where(fn ($q) => $q
                    ->where('user_id', $ownerId->value)
                    ->orWhereNull('user_id'));
            } else {
                $query->where('user_id', $ownerId->value);
            }
        } elseif ($includeSystem) {
            // Без владельца показываем только системные курсы.
            // Раньше здесь не было фильтра вовсе — и гость видел ЧУЖИЕ курсы.
            $query->whereNull('user_id');
        } else {
            // Ни владельца, ни системных — показывать нечего.
            return $this->emptyPage($page, $perPage);
        }

        $this->applyFilters($query, $taxId, $search);

        return $this->paginate($query, $page, $perPage);
    }

    public function listForStudent(
        UserId $studentId,
        ?TaxonomyId $taxId = null,
        ?string $search = null,
        int $page = 1,
        int $perPage = 20,
    ): Paginator {
        $query = CourseModel::query()
            ->whereIn('id', function ($sub) use ($studentId) {
                $sub->select('plane_schedules.object_id')
                    ->from('plane_schedules_users')
                    ->join('plane_schedules', 'plane_schedules.id', '=', 'plane_schedules_users.plane_schedule_id')
                    ->where('plane_schedules_users.user_id', $studentId->value)
                    ->whereNull('plane_schedules_users.deleted_at')
                    ->whereNull('plane_schedules.deleted_at')
                    ->where('plane_schedules.object', 'course');
            });

        $this->applyFilters($query, $taxId, $search);

        return $this->paginate($query, $page, $perPage);
    }

    public function isAssignedToStudent(CourseId $courseId, UserId $studentId): bool
    {
        return DB::table('plane_schedules_users')
            ->join('plane_schedules', 'plane_schedules.id', '=', 'plane_schedules_users.plane_schedule_id')
            ->where('plane_schedules_users.user_id', $studentId->value)
            ->whereNull('plane_schedules_users.deleted_at')
            ->whereNull('plane_schedules.deleted_at')
            ->where('plane_schedules.object', 'course')
            ->where('plane_schedules.object_id', $courseId->value)
            ->exists();
    }

    /**
     * Simple-пагинация листинга — та же, что в LessonController::list().
     *
     * Состава (themes) не грузим: листинг отдаёт только шапку.
     * Порядок — updated_at DESC, id DESC. Без уникального ключа в конце
     * порядка LIMIT/OFFSET между страницами может повторить или потерять
     * строку.
     *
     * @return Paginator<int, Course>
     */
    private function paginate(Builder $query, int $page, int $perPage): Paginator
    {
        return $query
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->simplePaginate(
                perPage: $perPage,
                columns: ['*'],
                pageName: 'page',
                page: $page,
            )
            ->through(fn (CourseModel $model): Course => $this->toDomain($model));
    }

    /**
     * Пустая страница: «показывать нечего» без обращения к БД.
     *
     * @return Paginator<int, Course>
     */
    private function emptyPage(int $page, int $perPage): Paginator
    {
        return new ConcretePaginator([], $perPage, $page);
    }

    /**
     * Общие фильтры листинга (§13.2): таксономия с потомками и поиск.
     *
     * Поиск — ILIKE по title и description: подстрока без учёта регистра,
     * иначе «Python» не находил бы «python». Подстановка «%q%» безопасна:
     * значение уходит параметром запроса, а не конкатенацией.
     */
    private function applyFilters(
        Builder $query,
        ?TaxonomyId $taxId,
        ?string $search,
    ): void {
        if ($taxId !== null) {
            $query->whereIn('tax_id', $this->taxonomySubtreeIds($taxId->value));
        }

        if ($search !== null && trim($search) !== '') {
            $pattern = '%' . trim($search) . '%';

            $query->where(fn (Builder $q) => $q
                ->where('title', 'ilike', $pattern)
                ->orWhere('description', 'ilike', $pattern));
        }
    }

    /**
     * Узел таксономии и все его потомки (PostgreSQL: WITH RECURSIVE).
     *
     * В моделях курсов хранится только сам узел — фильтр «курсы раздела
     * вместе с подразделами» раскрывается здесь. Корень дерева — parent_id
     * = -1, поэтому отсечения по NULL не требуется.
     *
     * @return list<int>
     */
    private function taxonomySubtreeIds(int $taxonomyId): array
    {
        $rows = DB::select(
            'WITH RECURSIVE descendants AS (
                SELECT id FROM taxonomies WHERE id = ?
                UNION
                SELECT t.id
                FROM taxonomies t
                JOIN descendants d ON t.parent_id = d.id
            )
            SELECT DISTINCT id FROM descendants',
            [$taxonomyId],
        );

        return array_map(static fn ($row): int => (int) $row->id, $rows);
    }

    /**
     * @deprecated Dormant: порог допуска временно не учитывается в решениях
     *             о доступе (см. docs/scheduler.md §2.3.6, §2.8).
     */
    public function typeThresholdsByCode(array $codes): array
    {
        if ($codes === []) {
            return [];
        }

        return LessonType::query()
            ->whereIn('code', $codes)
            ->pluck('next_lesson_threshold', 'code')
            ->map(fn ($value) => (float) $value)
            ->all();
    }

    // === Маппинг БД → домен ===

    private function toDomain(CourseModel $model): Course
    {
        $themes = [];

        foreach ($model->themes as $themeModel) {
            $themes[] = $this->themeToDomain($themeModel);
        }

        return Course::restore(
            id: new CourseId($model->id),
            userId: $model->user_id === null ? null : new UserId((int) $model->user_id),
            title: new CourseTitle($model->title),
            description: new CourseDescription((string) ($model->description ?? '')),
            locale: new Locale($model->locale),
            nextLessonThreshold: new NextLessonThreshold((float) $model->next_lesson_threshold),
            thresholdMultiplier: new ThresholdMultiplier((float) $model->threshold_multipler),
            taxId: $model->tax_id === null ? null : new TaxonomyId((int) $model->tax_id),
            themes: $themes,
            updatedAt: $model->updated_at === null
                ? null
                : DateTimeImmutable::createFromInterface($model->updated_at),
            published: (bool) $model->published,
            platform: (bool) $model->platform,
        );
    }

    private function themeToDomain(ThemeModel $model): CourseTheme
    {
        $lessons = [];

        foreach ($model->lessons as $lessonModel) {
            $lessons[] = new CourseLesson(
                lessonId: new LessonId((int) $lessonModel->lesson_id),
                order: (int) $lessonModel->order,
            );
        }

        return CourseTheme::restore(
            id: new CourseThemeId($model->id),
            title: $model->title,
            order: (int) $model->order,
            lessons: $lessons,
        );
    }

    // === Маппинг домен → БД ===

    private function persistHeader(Course $course): CourseModel
    {
        $id = $course->id();

        $model = $id === null
            ? new CourseModel()
            : CourseModel::query()->findOrFail($id->value);

        $model->user_id = $course->userId()?->value;
        $model->title = $course->title()->value;
        $model->description = $course->description()->value;
        $model->locale = $course->locale()->value;
        // next_lesson_threshold курса не пишем: значение задаётся БД-дефолтом,
        // в API его нет (docs/course-api-spec.md §1.1, §2.3–2.4).
        $model->threshold_multipler = $course->thresholdMultiplier()->value;
        $model->tax_id = $course->taxId()?->value;
        $model->published = $course->isPublished();
        $model->platform = $course->isPlatform();
        $model->save();

        return $model;
    }

    private function persistThemes(CourseModel $courseModel, Course $course): void
    {
        // Уникальный индекс (course_id, order) не переживает построчный upsert
        // при перестановке тем: сразу снимаем order со всех строк курса и
        // расставляем их заново на этапе persistTheme.
        $this->clearThemeOrders($courseModel);

        $keptThemeIds = [];
        $keptLessonIdsByTheme = [];

        foreach ($course->themes() as $theme) {
            $themeModel = $this->persistTheme($courseModel, $theme);
            $keptThemeIds[] = $themeModel->id;

            $keptLessonIdsByTheme[$themeModel->id] = $this->persistThemeLessons($themeModel, $theme);
        }

        // Удаляем темы, которых больше нет в агрегате.
        ThemeModel::query()
            ->where('course_id', $courseModel->id)
            ->when($keptThemeIds !== [], fn ($q) => $q->whereNotIn('id', $keptThemeIds))
            ->delete();

        // И уроки в оставшихся темах, которых больше нет.
        foreach ($keptLessonIdsByTheme as $themeId => $lessonIds) {
            ThemeLessonModel::query()
                ->where('theme_id', $themeId)
                ->when($lessonIds !== [], fn ($q) => $q->whereNotIn('id', $lessonIds))
                ->delete();
        }
    }

    /**
     * Сдвигает order всех тем курса в «безопасную» зону, чтобы уникальный
     * индекс (course_id, order) не мешал перестановке.
     *
     * Сдвигаем именно все строки курса, а не только id из агрегата: клиент
     * может не прислать id темы (тогда она создаётся заново), и старая строка
     * с тем же order останется в БД — новый insert упрётся в индекс
     * (course_id, order). «Безопасная зона» — отрицательные значения, чтобы
     * гарантированно не пересечься с 1..N, которые проставит persistTheme.
     */
    private function clearThemeOrders(CourseModel $courseModel): void
    {
        ThemeModel::query()
            ->where('course_id', $courseModel->id)
            ->update(['order' => DB::raw('-"order"')]);
    }

    private function persistTheme(CourseModel $courseModel, CourseTheme $theme): ThemeModel
    {
        $themeId = $theme->id();

        $model = $themeId === null
            ? new ThemeModel()
            : ThemeModel::query()->findOrFail($themeId->value);

        $model->course_id = $courseModel->id;
        $model->title = $theme->title();
        $model->order = $theme->order();
        $model->save();

        return $model;
    }

    /**
     * @return list<int> id сохранённых строк
     */
    private function persistThemeLessons(ThemeModel $themeModel, CourseTheme $theme): array
    {
        $kept = [];

        foreach ($theme->lessons() as $lesson) {
            $row = ThemeLessonModel::query()->firstOrNew([
                'theme_id' => $themeModel->id,
                'lesson_id' => $lesson->lessonId()->value,
            ]);

            $row->order = $lesson->order();
            $row->save();

            $kept[] = $row->id;
        }

        return $kept;
    }
}
