<?php

declare(strict_types=1);

namespace App\Listeners\Scheduling;

use App\Application\Scheduling\Actions\RecalculatePlanProgressAction;
use App\Domain\Learn\Enums\LearnStatus;
use App\Domain\Learn\Events\LearnStatusChanged;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Пересчёт прогресса плана, когда ученику выставлена оценка за урок
 * (docs/scheduler.md §2.3.3, §2.3.6, §2.6).
 *
 * Подписан на LearnStatusChanged, но реагирует только на graded:
 * in_progress/done на completion/grade плана не влияют. Пересчёт берёт
 * оценки строго по plane_schedule_id learn'а, поэтому другие планы/домены
 * не затрагиваются.
 *
 * Как и слушатель курсов, не бросает наружу: пересчёт идемпотентен,
 * следующее событие по ученику всё исправит.
 */
final class RecalculatePlanProgressOnLearnGraded implements ShouldQueueAfterCommit
{
    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(
        private RecalculatePlanProgressAction $recalculate,
    ) {}

    public function handle(LearnStatusChanged $event): void
    {
        if ($event->status !== LearnStatus::Graded) {
            return;
        }

        try {
            $planId = $event->planeScheduleId;
            $userId = $event->userId;

            // Обратная совместимость: старые события могли не нести
            // владельца/план. Один точечный запрос по learnId.
            if ($planId === null || $userId === null) {
                $row = DB::table('learns')
                    ->where('id', $event->learnId->value)
                    ->first(['user_id', 'plane_schedule_id']);

                $planId ??= $row?->plane_schedule_id;
                $userId ??= $row?->user_id;
            }

            if ($planId === null || $userId === null) {
                return;
            }

            $this->recalculate->execute(
                new PlaneScheduleId((int) $planId),
                new UserId((int) $userId),
            );
        } catch (\Throwable $e) {
            Log::error('RecalculatePlanProgressOnLearnGraded failed', [
                'learnId' => $event->learnId->value,
                'lessonId' => $event->lessonId->value,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
