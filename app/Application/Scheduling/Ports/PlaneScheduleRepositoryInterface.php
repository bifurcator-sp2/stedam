<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Ports;

use App\Application\Shared\Pagination\PaginatedResult;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use DateTimeImmutable;

/**
 * Репозиторий агрегата PlaneSchedule (docs/scheduler.md §2.6).
 */
interface PlaneScheduleRepositoryInterface
{
    public function findById(PlaneScheduleId $id): ?PlaneSchedule;

    /**
     * Активные (не удалённые) планы домена в порядке id — приоритет
     * распределения слотов (docs/scheduler.md §2.5.2).
     *
     * @return list<PlaneSchedule>
     */
    public function listActiveByDomain(LearnDomainId $domainId): array;

    /**
     * Постраничный список активных (не удалённых) планов домена для API
     * (docs/scheduler.md §2.6, этап 4). Порядок — по id.
     *
     * @return PaginatedResult<PlaneSchedule>
     */
    public function paginateActiveByDomain(
        LearnDomainId $domainId,
        int $page,
        int $perPage,
    ): PaginatedResult;

    /**
     * Активные планы, где преподаватель указан явно в teacher_id
     * (нужно для предупреждений о пересечениях преподавателя, §2.5.5).
     *
     * @return list<PlaneSchedule>
     */
    public function listActiveByTeacher(UserId $teacherId): array;

    /**
     * Планы (включая мягко удалённые), у которых updated_at строго новее
     * `$since` — для сканера изменений расписания.
     *
     * @return list<PlaneSchedule>
     */
    public function listUpdatedSince(DateTimeImmutable $since): array;

    public function save(PlaneSchedule $plan): PlaneSchedule;

    /**
     * Пересекается ли [from, to) с активным планом того же объекта в домене
     * (docs/scheduler.md §2.3.2).
     */
    public function hasOverlap(
        LearnDomainId $domainId,
        PlanObject $object,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        ?PlaneScheduleId $excludePlanId = null,
    ): bool;
}
