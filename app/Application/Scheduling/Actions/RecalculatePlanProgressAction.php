<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Actions;

use App\Application\Scheduling\Ports\PlaneScheduleUserRepositoryInterface;
use App\Application\Scheduling\Services\PlanProgressRecalculator;
use App\Application\Shared\Clock;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneScheduleUser;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;

/**
 * Пересчитать и сохранить прогресс ученика по плану
 * (docs/scheduler.md §2.3.3, §2.6: GetPlanProgressQuery).
 *
 * Идемпотентно. Вызывается при оценке learn (слушатель LearnStatusChanged),
 * вручную из API и запросом прогресса. Нет активной записи/плана — null.
 */
final readonly class RecalculatePlanProgressAction
{
    public function __construct(
        private PlanProgressRecalculator $recalculator,
        private PlaneScheduleUserRepositoryInterface $enrollments,
        private Clock $clock,
    ) {}

    public function execute(
        PlaneScheduleId $planId,
        UserId $studentId,
    ): ?PlaneScheduleUser {
        $updated = $this->recalculator->recalculate(
            $planId,
            $studentId,
            $this->clock->now(),
        );

        if ($updated === null || $updated->id() === null) {
            return $updated;
        }

        // Пустая запись (без оценок) тоже валидна: сохраняем, чтобы
        // зафиксировать updated_at пересчёта.
        return $this->enrollments->save($updated);
    }
}
