<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Ports;

use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;

/**
 * Уведомление ученика о записи на курс через расписание.
 *
 * Вызывается только при создании новой активной записи; повторный вызов
 * enroll() для уже записанного ученика уведомление не дублирует.
 */
interface StudentEnrollmentNotifierInterface
{
    /**
     * @param  UserId  $actorId  кто записал ученика; совпадает с $studentId
     *                           при самостоятельной записи
     */
    public function studentEnrolled(
        PlaneSchedule $plan,
        UserId $studentId,
        UserId $actorId,
    ): void;
}
