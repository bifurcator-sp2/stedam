<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Services;

use App\Application\Scheduling\Actions\AnalyzeUserScheduleConflictsAction;
use App\Application\Scheduling\Ports\PlaneScheduleUserRepositoryInterface;
use App\Application\Scheduling\Ports\StudentEnrollmentNotifierInterface;
use App\Application\Shared\Clock;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\Entities\PlaneScheduleUser;
use LogicException;

/**
 * Запись ученика на план + выдача первого блока learns (docs/scheduler.md
 * §2.3.3, §2.5.4).
 *
 * Первый блок — задания до первого занятия и само первое занятие. Следующие
 * занятия и задания между ними выдаются после прохождения занятия
 * (SequentialLessonMaterializer, слушатель LearnStatusChanged).
 *
 * Не открывает транзакцию: границей владеет вызывающий Action.
 */
final readonly class StudentEnrollmentService
{
    public function __construct(
        private PlaneScheduleUserRepositoryInterface $enrollments,
        private SequentialLessonMaterializer $materializer,
        private StudentEnrollmentNotifierInterface $notifications,
        private Clock $clock,
        private AnalyzeUserScheduleConflictsAction $conflictAnalysis,
    ) {}

    /**
     * @param bool $analyzeConflicts пересчитывать пересечения сразу после
     *        новой записи; CreatePlaneScheduleAction передаёт false, потому
     *        что анализирует уже после финального перепланирования домена
     */
    public function enroll(
        PlaneSchedule $plan,
        UserId $studentId,
        UserId $schedulerId,
        bool $analyzeConflicts = true,
    ): PlaneScheduleUser {
        $now = $this->clock->now();
        $planId = $plan->id()
            ?? throw new LogicException('Saved plane schedule must have an id');

        $existing = $this->enrollments->findActive($planId, $studentId);
        $enrollment = $existing ?? $this->enrollments->save(
            PlaneScheduleUser::enroll($planId, $studentId, $schedulerId, $now),
        );

        $this->materializer->materializeNext($plan, $studentId, $now);

        // Уведомляем только о новой записи: повторный enroll идемпотентен и
        // не должен порождать дубль сообщения.
        if ($existing === null) {
            $this->notifications->studentEnrolled($plan, $studentId, $schedulerId);

            if ($analyzeConflicts) {
                $this->conflictAnalysis->execute($studentId);
            }
        }

        return $enrollment;
    }
}
