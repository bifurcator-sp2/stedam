<?php

declare(strict_types=1);

namespace App\Infrastructure\Scheduling\Persistence;

use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Shared\Pagination\PaginatedResult;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\Exceptions\InvalidPlan;
use App\Domain\Scheduling\Exceptions\PlaneScheduleNotFound;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;
use App\Domain\Scheduling\ValueObjects\PlanRules;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use App\Models\PlaneSchedule as PlaneScheduleModel;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\QueryException;

final class EloquentPlaneScheduleRepository implements PlaneScheduleRepositoryInterface
{
    public function findById(PlaneScheduleId $id): ?PlaneSchedule
    {
        $model = PlaneScheduleModel::query()->find($id->value);

        return $model === null ? null : $this->toDomain($model);
    }

    public function listActiveByDomain(LearnDomainId $domainId): array
    {
        return PlaneScheduleModel::query()
            ->where('learn_domain_id', $domainId->value)
            ->orderBy('id')
            ->get()
            ->map(fn (PlaneScheduleModel $model): PlaneSchedule => $this->toDomain($model))
            ->all();
    }

    public function paginateActiveByDomain(
        LearnDomainId $domainId,
        int $page,
        int $perPage,
    ): PaginatedResult {
        $page = max(1, $page);
        $perPage = max(1, min($perPage, 100));

        $query = PlaneScheduleModel::query()
            ->where('learn_domain_id', $domainId->value);

        $total = (clone $query)->count();
        $models = $query
            ->orderBy('id')
            ->forPage($page, $perPage)
            ->get();

        return new PaginatedResult(
            items: $models->map(fn (PlaneScheduleModel $model): PlaneSchedule => $this->toDomain($model))->all(),
            total: $total,
            page: $page,
            perPage: $perPage,
        );
    }

    public function listActiveByTeacher(UserId $teacherId): array
    {
        return PlaneScheduleModel::query()
            ->where('teacher_id', $teacherId->value)
            ->orderBy('id')
            ->get()
            ->map(fn (PlaneScheduleModel $model): PlaneSchedule => $this->toDomain($model))
            ->all();
    }

    public function listUpdatedSince(DateTimeImmutable $since): array
    {
        return PlaneScheduleModel::query()
            ->withTrashed()
            ->where('updated_at', '>', $since)
            ->orderBy('id')
            ->get()
            ->map(fn (PlaneScheduleModel $model): PlaneSchedule => $this->toDomain($model))
            ->all();
    }

    public function save(PlaneSchedule $plan): PlaneSchedule
    {
        $id = $plan->id();

        if ($id === null) {
            $model = new PlaneScheduleModel();
        } else {
            $model = PlaneScheduleModel::query()->withTrashed()->find($id->value);
            if ($model === null) {
                throw PlaneScheduleNotFound::withId($id->value);
            }
        }

        $model->user_id = $plan->userId()->value;
        $model->teacher_id = $plan->teacherId()?->value;
        $model->date_from = $plan->dateFrom();
        $model->duration = $plan->duration();
        $model->date_to = $plan->dateTo();
        $model->object = $plan->object()->object;
        $model->object_id = $plan->object()->objectId;
        $model->learn_domain_id = $plan->learnDomainId()->value;
        $model->rules = $plan->rules()->toArray();
        $model->deleted_at = $plan->deletedAt();

        try {
            $model->save();
        } catch (QueryException $e) {
            // 23P01 = exclusion_violation (пересечение одинаковых объектов).
            if ((string) $e->getCode() === '23P01') {
                throw InvalidPlan::overlappingSameObject(
                    $plan->learnDomainId()->value,
                    $plan->object()->object,
                    $plan->object()->objectId,
                );
            }

            throw $e;
        }

        $fresh = PlaneScheduleModel::query()->withTrashed()->findOrFail($model->id);

        return $this->toDomain($fresh);
    }

    public function hasOverlap(
        LearnDomainId $domainId,
        PlanObject $object,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        ?PlaneScheduleId $excludePlanId = null,
    ): bool {
        // Raw-биндинги where не несут смещение: приводим моменты к UTC,
        // чтобы timestamptz-сравнение не зависело от зоны вызывающего.
        $utc = new DateTimeZone('UTC');
        $fromUtc = DateTimeImmutable::createFromInterface($from)->setTimezone($utc);
        $toUtc = DateTimeImmutable::createFromInterface($to)->setTimezone($utc);

        $query = PlaneScheduleModel::query()
            ->where('learn_domain_id', $domainId->value)
            ->where('object', $object->object)
            ->where('object_id', $object->objectId)
            ->where('date_from', '<', $toUtc)
            ->where('date_to', '>', $fromUtc);

        if ($excludePlanId !== null) {
            $query->whereKeyNot($excludePlanId->value);
        }

        return $query->exists();
    }

    private function toDomain(PlaneScheduleModel $model): PlaneSchedule
    {
        $rules = is_array($model->rules) ? $model->rules : [];

        return PlaneSchedule::restore(
            id: new PlaneScheduleId((int) $model->id),
            userId: new UserId((int) $model->user_id),
            teacherId: $model->teacher_id !== null
                ? new UserId((int) $model->teacher_id)
                : null,
            dateFrom: $this->toUtc($model->date_from),
            duration: (int) $model->duration,
            dateTo: $this->toUtc($model->date_to),
            object: new PlanObject((string) $model->object, (int) $model->object_id),
            learnDomainId: new LearnDomainId((int) $model->learn_domain_id),
            rules: PlanRules::fromArray($rules),
            createdAt: $model->created_at !== null
                ? $this->toUtc($model->created_at)
                : new DateTimeImmutable('now', new DateTimeZone('UTC')),
            updatedAt: $model->updated_at !== null
                ? $this->toUtc($model->updated_at)
                : new DateTimeImmutable('now', new DateTimeZone('UTC')),
            deletedAt: $model->deleted_at !== null
                ? $this->toUtc($model->deleted_at)
                : null,
        );
    }

    private function toUtc(DateTimeInterface $date): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($date)
            ->setTimezone(new DateTimeZone('UTC'));
    }
}
