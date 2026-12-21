<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Ports;

use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneScheduleUser;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;

interface PlaneScheduleUserRepositoryInterface
{
    /**
     * Активная (не удалённая) запись ученика на план.
     */
    public function findActive(PlaneScheduleId $planId, UserId $userId): ?PlaneScheduleUser;

    /**
     * @return list<PlaneScheduleUser>
     */
    public function listActiveByPlan(PlaneScheduleId $planId): array;

    /**
     * Активные записи ученика на планы (по всем доменам).
     *
     * @return list<PlaneScheduleUser>
     */
    public function listActiveByUser(UserId $userId): array;

    public function save(PlaneScheduleUser $enrollment): PlaneScheduleUser;
}
