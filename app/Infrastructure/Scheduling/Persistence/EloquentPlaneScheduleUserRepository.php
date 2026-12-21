<?php

declare(strict_types=1);

namespace App\Infrastructure\Scheduling\Persistence;

use App\Application\Scheduling\Ports\PlaneScheduleUserRepositoryInterface;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneScheduleUser;
use App\Domain\Scheduling\Exceptions\PlaneScheduleUserNotFound;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleUserId;
use App\Models\PlaneScheduleUser as PlaneScheduleUserModel;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

final class EloquentPlaneScheduleUserRepository implements PlaneScheduleUserRepositoryInterface
{
    public function findActive(PlaneScheduleId $planId, UserId $userId): ?PlaneScheduleUser
    {
        $model = PlaneScheduleUserModel::query()
            ->where('plane_schedule_id', $planId->value)
            ->where('user_id', $userId->value)
            ->first();

        return $model === null ? null : $this->toDomain($model);
    }

    public function listActiveByPlan(PlaneScheduleId $planId): array
    {
        return PlaneScheduleUserModel::query()
            ->where('plane_schedule_id', $planId->value)
            ->orderBy('id')
            ->get()
            ->map(fn (PlaneScheduleUserModel $model): PlaneScheduleUser => $this->toDomain($model))
            ->all();
    }

    public function listActiveByUser(UserId $userId): array
    {
        return PlaneScheduleUserModel::query()
            ->where('user_id', $userId->value)
            ->orderBy('id')
            ->get()
            ->map(fn (PlaneScheduleUserModel $model): PlaneScheduleUser => $this->toDomain($model))
            ->all();
    }

    public function save(PlaneScheduleUser $enrollment): PlaneScheduleUser
    {
        $id = $enrollment->id();

        if ($id === null) {
            $model = new PlaneScheduleUserModel();
        } else {
            $model = PlaneScheduleUserModel::query()->withTrashed()->find($id->value);
            if ($model === null) {
                throw PlaneScheduleUserNotFound::withId($id->value);
            }
        }

        $model->plane_schedule_id = $enrollment->planeScheduleId()->value;
        $model->user_id = $enrollment->userId()->value;
        $model->scheduler_id = $enrollment->schedulerId()->value;
        $model->completion = $enrollment->completion();
        $model->grade = $enrollment->grade();
        $model->deleted_at = $enrollment->deletedAt();

        $model->save();

        $fresh = PlaneScheduleUserModel::query()->withTrashed()->findOrFail($model->id);

        return $this->toDomain($fresh);
    }

    private function toDomain(PlaneScheduleUserModel $model): PlaneScheduleUser
    {
        return PlaneScheduleUser::restore(
            id: new PlaneScheduleUserId((int) $model->id),
            planeScheduleId: new PlaneScheduleId((int) $model->plane_schedule_id),
            userId: new UserId((int) $model->user_id),
            schedulerId: new UserId((int) $model->scheduler_id),
            completion: (float) $model->completion,
            grade: (float) $model->grade,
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
