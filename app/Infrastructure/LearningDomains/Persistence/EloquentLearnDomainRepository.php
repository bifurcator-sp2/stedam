<?php

declare(strict_types=1);

namespace App\Infrastructure\LearningDomains\Persistence;

use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Shared\Pagination\PaginatedResult;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\Enums\DomainType;
use App\Domain\LearningDomains\Exceptions\DuplicateDomain;
use App\Domain\LearningDomains\Exceptions\LearnDomainNotFound;
use App\Domain\LearningDomains\ValueObjects\DomainDescription;
use App\Domain\LearningDomains\ValueObjects\DomainTitle;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\Timezone;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;
use App\Models\LearnDomain as LearnDomainModel;
use App\Models\PlaneSchedule as PlaneScheduleModel;
use DateTimeImmutable;
use Illuminate\Database\QueryException;

/**
 * Eloquent-реализация репозитория доменов обучения.
 */
final class EloquentLearnDomainRepository implements LearnDomainRepositoryInterface
{
    public function findById(LearnDomainId $id): ?LearnDomain
    {
        $model = LearnDomainModel::query()->find($id->value);

        return $model === null ? null : $this->toDomain($model);
    }

    public function findPersonalByUser(UserId $userId): ?LearnDomain
    {
        $model = LearnDomainModel::query()
            ->where('user_id', $userId->value)
            ->where('type', DomainType::Personal->value)
            ->first();

        return $model === null ? null : $this->toDomain($model);
    }

    public function findTeacherGroupByUser(UserId $userId): ?LearnDomain
    {
        $model = LearnDomainModel::query()
            ->where('user_id', $userId->value)
            ->where('type', DomainType::GroupTeacher->value)
            ->first();

        return $model === null ? null : $this->toDomain($model);
    }

    public function listDueForDailyPlanning(DateTimeImmutable $now): array
    {
        return LearnDomainModel::query()
            ->orderBy('id')
            ->get()
            ->map(fn (LearnDomainModel $model): LearnDomain => $this->toDomain($model))
            ->filter(fn (LearnDomain $domain): bool => $this->isDue($domain, $now))
            ->values()
            ->all();
    }

    public function listUpdatedSince(DateTimeImmutable $since): array
    {
        return LearnDomainModel::query()
            ->where('updated_at', '>', $since)
            ->orderBy('id')
            ->get()
            ->map(fn (LearnDomainModel $model): LearnDomain => $this->toDomain($model))
            ->all();
    }

    public function lockById(LearnDomainId $id): ?LearnDomain
    {
        $model = LearnDomainModel::query()
            ->lockForUpdate()
            ->find($id->value);

        return $model === null ? null : $this->toDomain($model);
    }

    public function save(LearnDomain $domain): LearnDomain
    {
        $id = $domain->id();

        if ($id === null) {
            $model = new LearnDomainModel();
        } else {
            $model = LearnDomainModel::query()->find($id->value);
            if ($model === null) {
                throw LearnDomainNotFound::withId($id->value);
            }
        }

        $model->user_id = $domain->userId()->value;
        $model->type = $domain->type();
        $model->title = $domain->title()->value;
        $model->description = $domain->description();
        $model->timezone = $domain->timezone()->value;
        $model->rules = $domain->rules()->toArray();
        $model->conflicts = $domain->conflicts();
        $model->scheduled_date = $domain->scheduledDate();

        try {
            $model->save();
        } catch (QueryException $e) {
            // 23505 = unique_violation (частичные индексы personal/group.teacher).
            if ((string) $e->getCode() === '23505') {
                throw DuplicateDomain::forOwner(
                    $domain->userId()->value,
                    $domain->type()->value,
                );
            }

            throw $e;
        }

        $fresh = LearnDomainModel::query()->findOrFail($model->id);

        return $this->toDomain($fresh);
    }

    public function saveConflicts(LearnDomain $domain): LearnDomain
    {
        $id = $domain->id();

        if ($id === null) {
            throw LearnDomainNotFound::withId(0);
        }

        $model = LearnDomainModel::query()->find($id->value);

        if ($model === null) {
            throw LearnDomainNotFound::withId($id->value);
        }

        $model->conflicts = $domain->conflicts();
        $model->timestamps = false;
        $model->save();

        $fresh = LearnDomainModel::query()->findOrFail($model->id);

        return $this->toDomain($fresh);
    }

    public function delete(LearnDomainId $id): void
    {
        LearnDomainModel::query()->whereKey($id->value)->delete();
    }

    public function hasPlaneSchedules(LearnDomainId $id): bool
    {
        return PlaneScheduleModel::query()
            ->withTrashed()
            ->where('learn_domain_id', $id->value)
            ->exists();
    }

    public function paginateGroupDomains(
        bool $all,
        array $ownerIds,
        array $enrolledDomainIds,
        ?string $search,
        int $page,
        int $perPage,
    ): PaginatedResult {
        $query = LearnDomainModel::query()
            ->whereIn('type', [
                DomainType::GroupTeacher->value,
                DomainType::GroupOrganization->value,
            ]);

        if (!$all) {
            $query->where(function ($q) use ($ownerIds, $enrolledDomainIds): void {
                if ($ownerIds !== []) {
                    $q->whereIn('user_id', $ownerIds);
                }

                if ($enrolledDomainIds !== []) {
                    if ($ownerIds === []) {
                        $q->whereIn('id', $enrolledDomainIds);
                    } else {
                        $q->orWhereIn('id', $enrolledDomainIds);
                    }
                }

                if ($ownerIds === [] && $enrolledDomainIds === []) {
                    // Область видимости пуста — заведомо ложное условие.
                    $q->whereRaw('1 = 0');
                }
            });
        }

        $term = $search === null ? '' : trim($search);
        if ($term !== '') {
            $pattern = '%' . $term . '%';
            $query->where(function ($q) use ($pattern): void {
                $q->where('title', 'ilike', $pattern)
                    ->orWhere('description', 'ilike', $pattern);
            });
        }

        $total = (clone $query)->count();
        $models = $query
            ->orderBy('id')
            ->forPage($page, $perPage)
            ->get();

        return new PaginatedResult(
            items: $models->map(fn (LearnDomainModel $model): LearnDomain => $this->toDomain($model))->all(),
            total: $total,
            page: $page,
            perPage: $perPage,
        );
    }

    private function isDue(LearnDomain $domain, DateTimeImmutable $now): bool
    {
        $marker = $domain->scheduledDate();

        if ($marker === null) {
            return true;
        }

        $timezone = $domain->timezone()->toDateTimeZone();

        return LocalDate::fromDateTime($marker, $timezone)
            ->isBefore(LocalDate::fromDateTime($now, $timezone));
    }

    private function toDomain(LearnDomainModel $model): LearnDomain
    {
        $scheduledDate = $model->scheduled_date;
        $createdAt = $model->created_at;
        $updatedAt = $model->updated_at;

        return LearnDomain::restore(
            id: new LearnDomainId((int) $model->id),
            userId: new UserId((int) $model->user_id),
            type: $model->type,
            title: new DomainTitle((string) $model->title),
            description: new DomainDescription(
                $model->description === null ? null : (string) $model->description,
            ),
            timezone: new Timezone((string) $model->timezone),
            scheduledDate: $scheduledDate === null
                ? null
                : DateTimeImmutable::createFromInterface($scheduledDate),
            createdAt: $createdAt === null
                ? new DateTimeImmutable()
                : DateTimeImmutable::createFromInterface($createdAt),
            updatedAt: $updatedAt === null
                ? new DateTimeImmutable()
                : DateTimeImmutable::createFromInterface($updatedAt),
            rules: ScheduleRules::fromArray(
                is_array($model->rules) ? $model->rules : [],
            ),
            conflicts: is_array($model->conflicts) ? $model->conflicts : null,
        );
    }
}
