<?php

declare(strict_types=1);

namespace Tests\Support\Fakes;

use App\Application\Scheduling\Ports\PlaneScheduleUserRepositoryInterface;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneScheduleUser;
use App\Domain\Scheduling\Exceptions\PlaneScheduleUserNotFound;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleUserId;

final class InMemoryPlaneScheduleUserRepository implements PlaneScheduleUserRepositoryInterface
{
    /** @var array<int, PlaneScheduleUser> */
    public array $enrollments = [];

    public int $nextId = 1;

    public int $saveCalls = 0;

    public function findActive(PlaneScheduleId $planId, UserId $userId): ?PlaneScheduleUser
    {
        foreach ($this->enrollments as $enrollment) {
            if (! $enrollment->isDeleted()
                && $enrollment->planeScheduleId()->equals($planId)
                && $enrollment->userId()->equals($userId)
            ) {
                return $enrollment;
            }
        }

        return null;
    }

    public function listActiveByPlan(PlaneScheduleId $planId): array
    {
        return array_values(array_filter(
            $this->enrollments,
            static fn (PlaneScheduleUser $enrollment): bool => ! $enrollment->isDeleted()
                && $enrollment->planeScheduleId()->equals($planId),
        ));
    }

    public function listActiveByUser(UserId $userId): array
    {
        return array_values(array_filter(
            $this->enrollments,
            static fn (PlaneScheduleUser $enrollment): bool => ! $enrollment->isDeleted()
                && $enrollment->userId()->equals($userId),
        ));
    }

    public function save(PlaneScheduleUser $enrollment): PlaneScheduleUser
    {
        $this->saveCalls++;

        if ($enrollment->id() === null) {
            $enrollment = $enrollment->withId(new PlaneScheduleUserId($this->nextId++));
        } elseif (! isset($this->enrollments[$enrollment->id()->value])) {
            throw PlaneScheduleUserNotFound::withId($enrollment->id()->value);
        }

        $this->enrollments[$enrollment->id()->value] = $enrollment;

        return $enrollment;
    }
}
