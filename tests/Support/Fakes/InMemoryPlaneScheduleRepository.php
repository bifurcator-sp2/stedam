<?php

declare(strict_types=1);

namespace Tests\Support\Fakes;

use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Shared\Pagination\PaginatedResult;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\Exceptions\PlaneScheduleNotFound;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;
use App\Domain\Scheduling\ValueObjects\PlanObject;
use DateTimeImmutable;

final class InMemoryPlaneScheduleRepository implements PlaneScheduleRepositoryInterface
{
    /** @var array<int, PlaneSchedule> */
    public array $plans = [];

    public int $nextId = 1;

    public int $saveCalls = 0;

    public function findById(PlaneScheduleId $id): ?PlaneSchedule
    {
        $plan = $this->plans[$id->value] ?? null;

        return $plan === null || $plan->isDeleted() ? null : $plan;
    }

    public function listActiveByDomain(LearnDomainId $domainId): array
    {
        $plans = array_values(array_filter(
            $this->plans,
            static fn (PlaneSchedule $plan): bool => !$plan->isDeleted()
                && $plan->learnDomainId()->equals($domainId),
        ));

        usort($plans, static fn (PlaneSchedule $a, PlaneSchedule $b): int =>
            $a->id()?->value <=> $b->id()?->value
        );

        return $plans;
    }

    public function listActiveByTeacher(UserId $teacherId): array
    {
        $plans = array_values(array_filter(
            $this->plans,
            static fn (PlaneSchedule $plan): bool => !$plan->isDeleted()
                && $plan->teacherId()?->equals($teacherId) === true,
        ));

        usort($plans, static fn (PlaneSchedule $a, PlaneSchedule $b): int =>
            $a->id()?->value <=> $b->id()?->value
        );

        return $plans;
    }

    public function paginateActiveByDomain(
        LearnDomainId $domainId,
        int $page,
        int $perPage,
    ): PaginatedResult {
        $all = $this->listActiveByDomain($domainId);
        $page = max(1, $page);
        $perPage = max(1, min($perPage, 100));

        return new PaginatedResult(
            items: array_slice($all, ($page - 1) * $perPage, $perPage),
            total: count($all),
            page: $page,
            perPage: $perPage,
        );
    }

    public function listUpdatedSince(DateTimeImmutable $since): array
    {
        $plans = array_values(array_filter(
            $this->plans,
            static fn (PlaneSchedule $plan): bool =>
                $plan->updatedAt()->getTimestamp() > $since->getTimestamp(),
        ));

        usort($plans, static fn (PlaneSchedule $a, PlaneSchedule $b): int =>
            $a->id()?->value <=> $b->id()?->value
        );

        return $plans;
    }

    public function save(PlaneSchedule $plan): PlaneSchedule
    {
        $this->saveCalls++;

        if ($plan->id() === null) {
            $plan = $plan->withId(new PlaneScheduleId($this->nextId++));
        } elseif (!isset($this->plans[$plan->id()->value])) {
            throw PlaneScheduleNotFound::withId($plan->id()->value);
        }

        $this->plans[$plan->id()->value] = $plan;

        return $plan;
    }

    public function hasOverlap(
        LearnDomainId $domainId,
        PlanObject $object,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        ?PlaneScheduleId $excludePlanId = null,
    ): bool {
        foreach ($this->plans as $plan) {
            if ($plan->isDeleted()) {
                continue;
            }
            if ($excludePlanId !== null && $plan->id()?->equals($excludePlanId) === true) {
                continue;
            }
            if (!$plan->learnDomainId()->equals($domainId) || !$plan->object()->equals($object)) {
                continue;
            }

            $overlaps = $plan->dateFrom()->getTimestamp() < $to->getTimestamp()
                && $plan->dateTo()->getTimestamp() > $from->getTimestamp();

            if ($overlaps) {
                return true;
            }
        }

        return false;
    }

    public function add(PlaneSchedule $plan): PlaneSchedule
    {
        if ($plan->id() === null) {
            $plan = $plan->withId(new PlaneScheduleId($this->nextId++));
        }

        $this->plans[$plan->id()->value] = $plan;

        return $plan;
    }
}
