<?php

declare(strict_types=1);

namespace App\Infrastructure\Course\Persistence;

use App\Application\Course\DTOs\PublicCoursePlan;
use App\Application\Course\Ports\PublicCourseCatalogInterface;
use App\Application\LearningDomains\Ports\UserProfilePortInterface;
use App\Domain\Course\ValueObjects\TaxonomyId;
use App\Domain\Course\ValueObjects\UserId;
use App\Domain\LearningDomains\Enums\DomainType;
use App\Models\Taxonomy;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Каталог экземпляров курсов в публичных доменах преподавателей.
 *
 * Источник строки — не курс, а plane_schedules: один курс может идти
 * несколькими потоками (в разных доменах/с разными датами), и каждый такой
 * поток — отдельная карточка. Дополнительно в каталог попадают опубликованные
 * платформенные курсы, у которых нет действующего плана в публичном домене:
 * такой курс ученик может сам добавить в личное расписание, поэтому он тоже
 * должен быть виден в каталоге (без plane_schedule_id и даты начала).
 *
 * Преподаватель и город берутся из профиля пользователя teacher_id (для
 * платформенного курса без плана — из автора курса), вес и хлебные крошки — из
 * узла таксономии курса. Признаки записи вычисляются для пользователя,
 * делающего запрос.
 */
final readonly class EloquentPublicCourseCatalog implements PublicCourseCatalogInterface
{
    public function __construct(
        private UserProfilePortInterface $profiles,
    ) {}

    /**
     * @return Paginator<int, PublicCoursePlan>
     */
    public function paginate(
        UserId $viewerId,
        ?TaxonomyId $taxId = null,
        ?string $search = null,
        int $page = 1,
        int $perPage = 20,
    ): Paginator {
        $offset = ($page - 1) * $perPage;

        // Один каталог — два источника строк: экземпляры планов в публичных
        // доменах и опубликованные платформенные курсы без такого плана.
        // UNION ALL позволяет сортировать и пагинировать их одним запросом.
        $query = $this->planQuery($viewerId, $taxId, $search)
            ->unionAll($this->platformCourseQuery($viewerId, $taxId, $search));

        $rows = DB::query()
            ->fromSub($query, 'catalog_entries')
            ->orderByDesc('sort_at')
            ->orderByDesc('sort_id')
            ->offset($offset)
            ->limit($perPage + 1)
            ->get();

        $pageRows = $rows->take($perPage)->values();

        $profiles = $this->profiles->profiles(
            array_values(array_unique(array_filter(
                array_map(static fn (object $row): ?int => $row->teacher_id !== null
                    ? (int) $row->teacher_id
                    : null, $pageRows->all()),
            ))),
        );

        $breadcrumbs = $this->breadcrumbs(
            array_values(array_unique(array_filter(
                array_map(static fn (object $row): ?int => $row->course_tax_id !== null
                    ? (int) $row->course_tax_id
                    : null, $pageRows->all()),
            ))),
        );

        $items = $pageRows->map(function (object $row) use ($profiles, $breadcrumbs): PublicCoursePlan {
            $teacherId = $row->teacher_id !== null ? (int) $row->teacher_id : null;
            $teacherProfile = $teacherId !== null ? ($profiles[$teacherId] ?? null) : null;
            $courseTaxId = $row->course_tax_id !== null ? (int) $row->course_tax_id : null;
            $dateFrom = $row->date_from !== null
                ? (new DateTimeImmutable((string) $row->date_from))
                    ->setTimezone(new DateTimeZone('UTC'))
                : null;

            return new PublicCoursePlan(
                planeScheduleId: $row->plane_schedule_id !== null ? (int) $row->plane_schedule_id : null,
                courseId: (int) $row->course_id,
                title: (string) $row->course_title,
                description: (string) ($row->course_description ?? ''),
                dateFrom: $dateFrom,
                teacherId: $teacherId,
                teacherFullName: $teacherProfile['full_name'] ?? null,
                teacherCity: $teacherProfile['city'] ?? null,
                lessonsCount: (int) $row->lessons_count,
                weight: $row->course_weight !== null ? (float) $row->course_weight : null,
                taxId: $courseTaxId,
                breadcrumbs: $courseTaxId !== null ? ($breadcrumbs[$courseTaxId] ?? []) : [],
                isEnrolled: (bool) (int) $row->is_enrolled,
                wasEnrolled: (bool) (int) $row->was_enrolled,
                hasPendingRequest: (bool) (int) $row->has_pending_request,
                platform: (bool) (int) $row->course_platform,
            );
        });

        // total не считается отдельным COUNT: его достаточно, чтобы
        // LengthAwarePaginator корректно отдал has_more_pages/from/to.
        $total = $offset + $rows->count();

        return new LengthAwarePaginator(
            items: $items,
            total: $total,
            perPage: $perPage,
            currentPage: $page,
            options: ['pageName' => 'page'],
        );
    }

    /**
     * Экземпляры опубликованных курсов в действующих планах публичных доменов.
     */
    private function planQuery(
        UserId $viewerId,
        ?TaxonomyId $taxId,
        ?string $search,
    ): Builder {
        $query = DB::table('plane_schedules')
            ->join('learn_domains', 'learn_domains.id', '=', 'plane_schedules.learn_domain_id')
            ->join('courses', function ($join): void {
                $join->on('courses.id', '=', 'plane_schedules.object_id')
                    ->whereNull('courses.deleted_at');
            })
            ->leftJoin('taxonomies', function ($join): void {
                $join->on('taxonomies.id', '=', 'courses.tax_id')
                    ->whereNull('taxonomies.deleted_at');
            })
            ->where('plane_schedules.object', 'course')
            ->whereNull('plane_schedules.deleted_at')
            ->where('learn_domains.type', DomainType::GroupTeacher->value)
            ->where('courses.published', true)
            // Завершённые планы (date_to в прошлом) в каталог не попадают.
            // Моменты сравниваются в часовом поясе домена плана: для
            // timestamptz это сохраняет абсолютный порядок, но явно
            // фиксирует локальную дату/время домена курса.
            ->whereRaw(
                '(plane_schedules.date_to AT TIME ZONE learn_domains.timezone) > '
                .'(?::timestamptz AT TIME ZONE learn_domains.timezone)',
                [now()->toIso8601String()],
            )
            ->select([
                'plane_schedules.id as sort_id',
                'plane_schedules.id as plane_schedule_id',
                'plane_schedules.updated_at as sort_at',
                'courses.id as course_id',
                'courses.title as course_title',
                'courses.description as course_description',
                'courses.tax_id as course_tax_id',
                DB::raw('CASE WHEN courses.platform THEN 1 ELSE 0 END as course_platform'),
                'plane_schedules.date_from as date_from',
                'plane_schedules.teacher_id as teacher_id',
                'taxonomies.weight as course_weight',
            ]);

        $this->applyFilters($query, $taxId, $search);
        $this->selectComputedFields($query, $viewerId);

        return $query;
    }

    /**
     * Опубликованные платформенные курсы, для которых нет действующего плана
     * в публичном домене преподавателя. Если такой план есть, курс уже
     * представлен строкой плана и второй карточки не получает.
     */
    private function platformCourseQuery(
        UserId $viewerId,
        ?TaxonomyId $taxId,
        ?string $search,
    ): Builder {
        $query = DB::table('courses')
            ->leftJoin('taxonomies', function ($join): void {
                $join->on('taxonomies.id', '=', 'courses.tax_id')
                    ->whereNull('taxonomies.deleted_at');
            })
            ->whereNull('courses.deleted_at')
            ->where('courses.published', true)
            ->where('courses.platform', true)
            ->whereNotExists(function ($sub): void {
                $sub->select(DB::raw(1))
                    ->from('plane_schedules as ps_active')
                    ->join('learn_domains as ld_active', 'ld_active.id', '=', 'ps_active.learn_domain_id')
                    ->whereColumn('ps_active.object_id', 'courses.id')
                    ->where('ps_active.object', 'course')
                    ->whereNull('ps_active.deleted_at')
                    ->where('ld_active.type', DomainType::GroupTeacher->value)
                    ->whereRaw(
                        '(ps_active.date_to AT TIME ZONE ld_active.timezone) > '
                        .'(?::timestamptz AT TIME ZONE ld_active.timezone)',
                        [now()->toIso8601String()],
                    );
            })
            ->select([
                'courses.id as sort_id',
                DB::raw('CAST(NULL AS bigint) as plane_schedule_id'),
                'courses.updated_at as sort_at',
                'courses.id as course_id',
                'courses.title as course_title',
                'courses.description as course_description',
                'courses.tax_id as course_tax_id',
                DB::raw('1 as course_platform'),
                DB::raw('CAST(NULL AS timestamptz) as date_from'),
                'courses.user_id as teacher_id',
                'taxonomies.weight as course_weight',
            ]);

        $this->applyFilters($query, $taxId, $search);
        $this->selectPlatformComputedFields($query, $viewerId);

        return $query;
    }

    private function applyFilters(
        Builder $query,
        ?TaxonomyId $taxId,
        ?string $search,
    ): void {
        if ($taxId !== null) {
            $query->whereIn('courses.tax_id', $this->taxonomySubtreeIds($taxId->value));
        }

        if ($search !== null && trim($search) !== '') {
            $pattern = '%'.trim($search).'%';

            $query->where(fn (Builder $q) => $q
                ->where('courses.title', 'ilike', $pattern)
                ->orWhere('courses.description', 'ilike', $pattern));
        }
    }

    private function selectComputedFields(Builder $query, UserId $viewerId): void
    {
        $query->selectSub($this->lessonsCountSubquery(), 'lessons_count');

        $query->selectRaw(
            'CASE WHEN EXISTS ('
            .'SELECT 1 FROM plane_schedules_users psu '
            .'WHERE psu.plane_schedule_id = plane_schedules.id '
            .'AND psu.user_id = ? AND psu.deleted_at IS NULL) '
            .'THEN 1 ELSE 0 END AS is_enrolled',
            [$viewerId->value],
        );

        // «Имел запись на курс» — исторический факт: учитываем и удалённые
        // записи/планы, важен сам факт когда-либо бывшей записи на этот курс.
        $query->selectRaw($this->wasEnrolledSelectSql(), [$viewerId->value]);

        // Есть ли у пользователя активная (не терминальная) заявка
        // StudentToPlaneSchedule именно на этот экземпляр плана: created/
        // pending/approved — та же трактовка «в рассмотрении», что и в
        // обработчике заявки (rejected/done/error — уже закрытые).
        $query->selectRaw(
            'CASE WHEN EXISTS ('
            .'SELECT 1 FROM requested_actions ra '
            .'WHERE ra.user_id = ? '
            ."AND ra.handler = 'StudentToPlaneSchedule' "
            ."AND ra.status NOT IN ('rejected', 'done', 'error') "
            ."AND ra.payload->>'plane_schedule_id' = plane_schedules.id::text) "
            .'THEN 1 ELSE 0 END AS has_pending_request',
            [$viewerId->value],
        );
    }

    /**
     * Признаки записи для платформенного курса без плана: запись считается
     * активной, если у пользователя есть запись на любой неудалённый план
     * этого курса (например, созданный самостоятельной записью).
     */
    private function selectPlatformComputedFields(Builder $query, UserId $viewerId): void
    {
        $query->selectSub($this->lessonsCountSubquery(), 'lessons_count');

        $query->selectRaw(
            'CASE WHEN EXISTS ('
            .'SELECT 1 FROM plane_schedules_users psu '
            .'INNER JOIN plane_schedules ps_enroll ON ps_enroll.id = psu.plane_schedule_id '
            .'WHERE psu.user_id = ? AND psu.deleted_at IS NULL '
            ."AND ps_enroll.object = 'course' AND ps_enroll.object_id = courses.id "
            .'AND ps_enroll.deleted_at IS NULL) '
            .'THEN 1 ELSE 0 END AS is_enrolled',
            [$viewerId->value],
        );

        $query->selectRaw($this->wasEnrolledSelectSql(), [$viewerId->value]);
        $query->selectRaw('0 as has_pending_request');
    }

    private function lessonsCountSubquery(): Builder
    {
        return DB::table('course_theme_lessons as ctl')
            ->join('course_themes as ct', 'ct.id', '=', 'ctl.theme_id')
            ->selectRaw('COUNT(*)')
            ->whereColumn('ct.course_id', 'courses.id');
    }

    private function wasEnrolledSelectSql(): string
    {
        return 'CASE WHEN EXISTS ('
            .'SELECT 1 FROM plane_schedules_users psu_hist '
            .'INNER JOIN plane_schedules ps_hist ON ps_hist.id = psu_hist.plane_schedule_id '
            .'WHERE psu_hist.user_id = ? AND ps_hist.object = \'course\' '
            .'AND ps_hist.object_id = courses.id) '
            .'THEN 1 ELSE 0 END AS was_enrolled';
    }

    /**
     * Узел таксономии и все его потомки (PostgreSQL WITH RECURSIVE).
     *
     * @return list<int>
     */
    private function taxonomySubtreeIds(int $taxonomyId): array
    {
        $rows = DB::select(
            'WITH RECURSIVE descendants AS (
                SELECT id FROM taxonomies WHERE id = ? AND deleted_at IS NULL
                UNION
                SELECT t.id
                FROM taxonomies t
                JOIN descendants d ON t.parent_id = d.id
                WHERE t.deleted_at IS NULL
            )
            SELECT DISTINCT id FROM descendants',
            [$taxonomyId],
        );

        return array_map(static fn ($row): int => (int) $row->id, $rows);
    }

    /**
     * Хлебные крошки (от корня к узлу) для набора tax_id одним батчем.
     *
     * @param  list<int>  $taxIds
     * @return array<int, list<array{id: int, title: string|null}>>
     */
    private function breadcrumbs(array $taxIds): array
    {
        $taxIds = array_values(array_unique($taxIds));
        if ($taxIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($taxIds), '?'));

        $rows = DB::select(
            'WITH RECURSIVE ancestors AS (
                SELECT id, parent_id FROM taxonomies
                WHERE id IN ('.$placeholders.') AND deleted_at IS NULL
                UNION
                SELECT t.id, t.parent_id
                FROM taxonomies t
                JOIN ancestors a ON t.id = a.parent_id
                WHERE t.deleted_at IS NULL
            )
            SELECT DISTINCT id FROM ancestors',
            $taxIds,
        );

        $ancestorIds = array_map(static fn ($row): int => (int) $row->id, $rows);
        if ($ancestorIds === []) {
            return [];
        }

        $nodes = Taxonomy::query()
            ->with('translations')
            ->whereIn('id', $ancestorIds)
            ->get()
            ->keyBy('id');

        $result = [];
        foreach ($taxIds as $taxId) {
            $node = $nodes->get($taxId);
            if ($node === null) {
                $result[$taxId] = [];

                continue;
            }

            $path = [];
            $guard = 0;
            while ($node !== null && $guard++ < 1000) {
                array_unshift($path, [
                    'id' => (int) $node->id,
                    'title' => $node->title,
                ]);

                $parentId = (int) $node->parent_id;
                if ($parentId <= 0) {
                    break;
                }

                $node = $nodes->get($parentId);
            }

            $result[$taxId] = $path;
        }

        return $result;
    }
}
