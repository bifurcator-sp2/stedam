<?php

declare(strict_types=1);

namespace App\Infrastructure\Course\Persistence;

use App\Application\Course\DTOs\PublicCoursePlan;
use App\Application\Course\Ports\PublicCourseCatalogInterface;
use App\Application\LearningDomains\Ports\UserProfilePortInterface;
use App\Domain\Course\ValueObjects\TaxonomyId;
use App\Domain\Course\ValueObjects\UserId;
use App\Domain\LearningDomains\Enums\DomainType;
use App\Models\PlaneSchedule as PlaneScheduleModel;
use App\Models\Taxonomy;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Каталог экземпляров курсов в публичных доменах преподавателей.
 *
 * Источник строки — не курс, а plane_schedules: один курс может идти
 * несколькими потоками (в разных доменах/с разными датами), и каждый такой
 * поток — отдельная карточка. Преподаватель и город берутся из профиля
 * пользователя plane_schedules.teacher_id, вес и хлебные крошки — из узла
 * таксономии курса. Оба признака записи вычисляются для пользователя,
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
        $query = PlaneScheduleModel::query()
            ->select([
                'plane_schedules.*',
                'courses.id as course_id',
                'courses.title as course_title',
                'courses.description as course_description',
                'courses.tax_id as course_tax_id',
                'taxonomies.weight as course_weight',
            ])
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
            );

        $this->applyFilters($query, $taxId, $search);
        $this->selectComputedFields($query, $viewerId);

        $paginator = $query
            ->orderByDesc('plane_schedules.updated_at')
            ->orderByDesc('plane_schedules.id')
            ->simplePaginate(
                perPage: $perPage,
                columns: ['*'],
                pageName: 'page',
                page: $page,
            );

        /** @var list<PlaneScheduleModel> $models */
        $models = $paginator->items();

        $profiles = $this->profiles->profiles(
            array_values(array_unique(array_filter(
                array_map(static fn (PlaneScheduleModel $model): ?int => $model->teacher_id,
                    $models),
            ))),
        );

        $breadcrumbs = $this->breadcrumbs(
            array_values(array_unique(array_filter(
                array_map(static fn (PlaneScheduleModel $model): ?int => $model->course_tax_id,
                    $models),
            ))),
        );

        return $paginator->through(
            static function (PlaneScheduleModel $model) use ($profiles, $breadcrumbs): PublicCoursePlan {
                $teacherId = $model->teacher_id !== null ? (int) $model->teacher_id : null;
                $teacherProfile = $teacherId !== null ? ($profiles[$teacherId] ?? null) : null;
                $courseTaxId = $model->course_tax_id !== null ? (int) $model->course_tax_id : null;

                return new PublicCoursePlan(
                    planeScheduleId: (int) $model->id,
                    courseId: (int) $model->course_id,
                    title: (string) $model->course_title,
                    description: (string) ($model->course_description ?? ''),
                    dateFrom: DateTimeImmutable::createFromInterface($model->date_from)
                        ->setTimezone(new DateTimeZone('UTC')),
                    teacherId: $teacherId,
                    teacherFullName: $teacherProfile['full_name'] ?? null,
                    teacherCity: $teacherProfile['city'] ?? null,
                    lessonsCount: (int) $model->lessons_count,
                    weight: $model->course_weight !== null ? (float) $model->course_weight : null,
                    taxId: $courseTaxId,
                    breadcrumbs: $courseTaxId !== null ? ($breadcrumbs[$courseTaxId] ?? []) : [],
                    isEnrolled: (bool) (int) $model->is_enrolled,
                    wasEnrolled: (bool) (int) $model->was_enrolled,
                    hasPendingRequest: (bool) (int) $model->has_pending_request,
                );
            },
        );
    }

    /**
     * @param  Builder<PlaneScheduleModel>  $query
     */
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

    /**
     * @param  Builder<PlaneScheduleModel>  $query
     */
    private function selectComputedFields(Builder $query, UserId $viewerId): void
    {
        $lessonsCount = DB::table('course_theme_lessons as ctl')
            ->join('course_themes as ct', 'ct.id', '=', 'ctl.theme_id')
            ->selectRaw('COUNT(*)')
            ->whereColumn('ct.course_id', 'courses.id');

        $query->selectSub($lessonsCount, 'lessons_count');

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
        $query->selectRaw(
            'CASE WHEN EXISTS ('
            .'SELECT 1 FROM plane_schedules_users psu_hist '
            .'INNER JOIN plane_schedules ps_hist ON ps_hist.id = psu_hist.plane_schedule_id '
            ."WHERE psu_hist.user_id = ? AND ps_hist.object = 'course' "
            .'AND ps_hist.object_id = courses.id) '
            .'THEN 1 ELSE 0 END AS was_enrolled',
            [$viewerId->value],
        );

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
