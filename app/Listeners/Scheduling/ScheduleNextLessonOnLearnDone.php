<?php

declare(strict_types=1);

namespace App\Listeners\Scheduling;

use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Services\SequentialLessonMaterializer;
use App\Application\Shared\Clock;
use App\Domain\Learn\Enums\LearnStatus;
use App\Domain\Learn\Events\LearnStatusChanged;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * После прохождения занятия (done) выдаёт следующий блок learns:
 * задания между занятиями и следующее занятие (docs/scheduler.md §2.3.3).
 *
 * Материализатор идемпотентен: событие можно обработать повторно, а для
 * заданий и уже выданных занятий он ничего не создаст.
 */
final class ScheduleNextLessonOnLearnDone implements ShouldQueueAfterCommit
{
    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(
        private SequentialLessonMaterializer $materializer,
        private PlaneScheduleRepositoryInterface $plans,
        private Clock $clock,
    ) {}

    public function handle(LearnStatusChanged $event): void
    {
        if ($event->status !== LearnStatus::Done) {
            return;
        }

        try {
            $planId = $event->planeScheduleId;
            $userId = $event->userId;

            // Обратная совместимость: старые события могли не нести
            // владельца/план.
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

            $plan = $this->plans->findById(new PlaneScheduleId((int) $planId));

            if ($plan === null) {
                return;
            }

            $this->materializer->materializeNext(
                $plan,
                new UserId((int) $userId),
                $this->clock->now(),
            );
        } catch (\Throwable $e) {
            Log::error('ScheduleNextLessonOnLearnDone failed', [
                'learnId' => $event->learnId->value,
                'lessonId' => $event->lessonId->value,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
