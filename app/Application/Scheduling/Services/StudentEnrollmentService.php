<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Services;

use App\Application\Scheduling\Ports\LearnSchedulePortInterface;
use App\Application\Scheduling\Ports\PlaneScheduleUserRepositoryInterface;
use App\Application\Scheduling\Ports\StudentEnrollmentNotifierInterface;
use App\Application\Shared\Clock;
use App\Domain\Learn\ValueObjects\LessonId as LearnLessonId;
use App\Domain\Learn\ValueObjects\UserId as LearnUserId;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\Entities\PlaneScheduleUser;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use DateTimeImmutable;
use LogicException;

/**
 * Запись ученика на план + материализация learns (docs/scheduler.md §2.3.3,
 * §2.5.4).
 *
 * Не открывает транзакцию: границей владеет вызывающий Action.
 */
final readonly class StudentEnrollmentService
{
    public function __construct(
        private PlaneScheduleUserRepositoryInterface $enrollments,
        private LearnSchedulePortInterface $learns,
        private DomainScheduleCalculator $calculator,
        private LearnDomainRepositoryInterface $domains,
        private StudentEnrollmentNotifierInterface $notifications,
        private Clock $clock,
    ) {}

    public function enroll(
        PlaneSchedule $plan,
        UserId $studentId,
        UserId $schedulerId,
    ): PlaneScheduleUser {
        $now = $this->clock->now();
        $planId = $plan->id()
            ?? throw new LogicException('Saved plane schedule must have an id');

        $domain = $this->domains->findById($plan->learnDomainId())
            ?? throw new LogicException('Learn domain for plan not found');

        $existing = $this->enrollments->findActive($planId, $studentId);
        $enrollment = $existing ?? $this->enrollments->save(
            PlaneScheduleUser::enroll($planId, $studentId, $schedulerId, $now),
        );

        $this->materializeLearns($plan, $studentId, $now);

        // Уведомляем только о новой записи: повторный enroll идемпотентен и
        // не должен порождать дубль сообщения.
        if ($existing === null) {
            $this->notifications->studentEnrolled($plan, $studentId, $schedulerId);
        }

        return $enrollment;
    }

    private function materializeLearns(
        PlaneSchedule $plan,
        UserId $studentId,
        DateTimeImmutable $now,
    ): void {
        $domain = $this->domains->findById($plan->learnDomainId())
            ?? throw new LogicException('Learn domain for plan not found');
        $planId = $plan->id()
            ?? throw new LogicException('Saved plane schedule must have an id');

        $schedule = $this->calculator->planForPlan($domain, $plan);
        $tz = $domain->timezone()->toDateTimeZone();

        $today = LocalDate::fromDateTime($now, $tz);
        $startDate = LocalDate::fromDateTime($plan->dateFrom(), $tz);
        $occurrences = $schedule->occurrences();

        if ($startDate->isAfter($today)) {
            // План ещё не начался: персистим первый урок, как при обычной
            // записи на курс.
            $toMaterialize = [$occurrences[0]];
        } else {
            $toMaterialize = array_values(array_filter(
                $occurrences,
                static fn ($occurrence): bool => !LocalDate::fromDateTime(
                    $occurrence->interval->start,
                    $tz,
                )->isAfter($today),
            ));

            // Курс числится уже идущим, но до сегодня занятий ещё не было
            // (праздники/выходные) — создаём первый запланированный урок.
            if ($toMaterialize === []) {
                $toMaterialize = [$occurrences[0]];
            }
        }

        foreach ($toMaterialize as $occurrence) {
            $this->learns->schedule(
                studentId: new LearnUserId($studentId->value),
                lessonId: new LearnLessonId($occurrence->lessonId),
                learnDomainId: $plan->learnDomainId(),
                planeScheduleId: $planId,
                scheduledAt: $occurrence->interval->start,
                now: $now,
            );
        }
    }
}
